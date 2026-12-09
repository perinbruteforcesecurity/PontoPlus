<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Queued job: Deactivate all per-member Google Wallet pass objects.
 * Dispatched when google_wallet_enabled is toggled off or the model is deactivated.
 */

namespace App\Jobs;

use App\Models\Card;
use App\Models\StampCard;
use App\Models\Voucher;
use App\Services\GoogleWalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DeactivateGoogleWalletPasses implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public string $type,
        public string $modelId,
    ) {
        $this->onQueue('google-wallet');
    }

    public function handle(GoogleWalletService $service): void
    {
        $model = match ($this->type) {
            'loyalty' => Card::findOrFail($this->modelId),
            'stamp' => StampCard::findOrFail($this->modelId),
            'offer' => Voucher::findOrFail($this->modelId),
        };

        $members = $model->members;

        foreach ($members as $member) {
            try {
                $service->revokeObject(
                    $service->buildObjectId($model, $member, $this->type)
                );
            } catch (\Exception $e) {
                // Log but continue — don't let one failure block others
                Log::warning('Google Wallet deactivation failed for member', [
                    'model_id' => $this->modelId,
                    'member_id' => $member->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
