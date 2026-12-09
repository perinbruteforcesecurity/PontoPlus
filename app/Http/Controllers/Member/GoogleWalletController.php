<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Google Wallet Controller
 *
 * Handles the "Add to Google Wallet" flow for members who are not yet
 * enrolled in a card. Auto-enrolls the member, provisions the pass
 * object, and redirects to the Google Wallet save URL.
 *
 * Design: The save handler provisions the class + object SYNCHRONOUSLY
 * within a ~3 second timeout to avoid the enrollment→click race window.
 * On timeout or API failure it falls back to async job dispatch + a
 * "pass is being prepared" redirect so the member experience is never
 * broken.
 */

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Jobs\ProvisionGoogleWalletClass;
use App\Jobs\ProvisionGoogleWalletPass;
use App\Models\Card;
use App\Models\StampCard;
use App\Models\Voucher;
use App\Services\GoogleWalletService;
use App\Services\StampService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GoogleWalletController extends Controller
{
    /**
     * Maximum connect timeout (seconds) for the synchronous Google API call.
     * Applies ONLY to this request path — queued jobs use the default client.
     */
    private const CONNECT_TIMEOUT = 2;

    /**
     * Maximum total timeout (seconds) for the synchronous Google API call.
     * Budget covers both the class and object provisioning calls.
     */
    private const READ_TIMEOUT = 3;

    /**
     * Enroll the member in the card (if needed) and redirect to Google Wallet.
     *
     * This endpoint handles the flow for non-enrolled members:
     * 1. Verify the member is authenticated
     * 2. Auto-enroll the member in the card/stamp/voucher
     * 3. Provision the Google Wallet pass object (synchronously within timeout)
     * 4. Redirect to the Google Wallet save URL
     *
     * On timeout or API failure: dispatches existing provision jobs for
     * background completion and redirects back with a friendly message.
     */
    public function save(string $locale, string $type, string $modelId, Request $request): RedirectResponse
    {
        // Require authenticated member
        if (! auth('member')->check()) {
            session()->put('from.member', url()->current());

            return redirect()->route('member.login');
        }

        if (! config('default.feature_google_wallet')) {
            abort(404);
        }

        $member = auth('member')->user();

        // Resolve the model
        $model = match ($type) {
            'loyalty' => Card::find($modelId),
            'stamp' => StampCard::find($modelId),
            'offer' => Voucher::find($modelId),
            default => null,
        };

        if (! $model) {
            abort(404);
        }

        // Verify gates: partner permission + card toggle
        // Card/StampCard have 'partner'; Voucher only has 'creator'
        $partner = match ($type) {
            'loyalty', 'stamp' => $model->loadMissing('partner')->partner,
            'offer' => $model->loadMissing('creator')->creator,
        };
        if (! $partner || ! ($partner->meta['google_wallet_permission'] ?? false)) {
            abort(403);
        }
        if (! ($model->meta['google_wallet_enabled'] ?? false)) {
            abort(403);
        }

        // Auto-enroll the member if not already enrolled.
        // Each model type has its own enrollment mechanism:
        // - Card (loyalty): simple pivot, syncWithoutDetaching works
        // - StampCard: requires StampCardMember model with UUID PK (use StampService)
        // - Voucher: pivot with extra columns (use attach with attributes)
        $isEnrolled = $model->members()->where('members.id', $member->id)->exists();
        if (! $isEnrolled) {
            match ($type) {
                'loyalty' => $model->members()->syncWithoutDetaching([$member->id]),
                'stamp'   => app(StampService::class)->enrollMember($model, $member),
                'offer'   => $member->vouchers()->attach($model->id, [
                    'claimed_via' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]),
            };
        }

        // Provision the pass (class + object) and generate save URL.
        //
        // Happy path: synchronous provisioning within a tight timeout budget
        // ensures the class + object exist in Google before the redirect.
        //
        // Fallback: on timeout or API failure, dispatch the existing provision
        // jobs for background completion and redirect back with a "preparing"
        // message so the member can retry in a few seconds.
        try {
            $walletService = app(GoogleWalletService::class)
                ->withHttpTimeout(self::CONNECT_TIMEOUT, self::READ_TIMEOUT);

            // Provision class + object SYNCHRONOUSLY before redirecting.
            match ($type) {
                'loyalty' => $walletService->createOrUpdateLoyaltyClass($model),
                'stamp'   => $walletService->createOrUpdateGenericClass($model),
                'offer'   => $walletService->createOrUpdateOfferClass($model),
            };
            match ($type) {
                'loyalty' => $walletService->createOrUpdateLoyaltyObject($model, $member),
                'stamp'   => $walletService->createOrUpdateGenericObject($model, $member),
                'offer'   => $walletService->createOrUpdateOfferObject($model, $member),
            };

            $objectId = $walletService->buildObjectId($model, $member, $type);
            $saveUrl = $walletService->generateSaveUrl($objectId, $type);

            return redirect()->away($saveUrl);
        } catch (\Throwable $e) {
            // ── Graceful fallback: async dispatch + friendly redirect ────
            Log::warning('Google Wallet synchronous provisioning failed, falling back to async.', [
                'type'      => $type,
                'modelId'   => $modelId,
                'memberId'  => $member->id,
                'exception' => $e->getMessage(),
            ]);

            // Dispatch the EXISTING provision jobs so the pass is created in
            // the background. The member can click the button again in a few
            // seconds once the jobs complete.
            ProvisionGoogleWalletClass::dispatch($type, $model->id)
                ->onQueue('google-wallet');
            ProvisionGoogleWalletPass::dispatch($type, $model->id, $member->id)
                ->onQueue('google-wallet');

            // Redirect back to the card/stamp/voucher detail page with a
            // translatable "preparing" message instead of a raw error.
            $route = match ($type) {
                'loyalty' => route('member.card', ['card_id' => $modelId]),
                'stamp' => route('member.stamp-card', ['stamp_card_id' => $modelId]),
                'offer' => route('member.voucher', ['voucher_id' => $modelId]),
            };

            return redirect($route)->with('toast', [
                'type' => 'info',
                'text' => trans('common.google_wallet_pass_preparing'),
            ]);
        }
    }
}
