<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Queued job: Update a per-member Google Wallet pass object on data changes.
 * Dispatched by observers when points, stamps, or voucher status change.
 */

namespace App\Jobs;

use App\Models\Card;
use App\Models\Member;
use App\Models\StampCard;
use App\Models\Voucher;
use App\Services\GoogleWalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class UpdateGoogleWalletPass implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public string $type,
        public string $modelId,
        public string $memberId,
    ) {
        $this->onQueue('google-wallet');
    }

    public function handle(GoogleWalletService $service): void
    {
        $member = Member::find($this->memberId);
        if (! $member) {
            return;
        }

        try {
            match ($this->type) {
                'loyalty' => $service->createOrUpdateLoyaltyObject(
                    Card::findOrFail($this->modelId), $member
                ),
                'stamp' => $service->createOrUpdateGenericObject(
                    StampCard::findOrFail($this->modelId), $member
                ),
                'offer' => $service->createOrUpdateOfferObject(
                    Voucher::findOrFail($this->modelId), $member
                ),
            };
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Google Wallet pass update failed: ' . $e->getMessage(), [
                'type' => $this->type,
                'modelId' => $this->modelId,
                'memberId' => $this->memberId,
            ]);

            if ($this->job && ! ($this->job->getConnectionName() === 'sync')) {
                throw $e;
            }
        }
    }
}
