<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Queued job: Create or update a Google Wallet pass class.
 * Dispatched when a partner enables google_wallet_enabled on a card/stamp/voucher.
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

class ProvisionGoogleWalletClass implements ShouldQueue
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
        try {
            match ($this->type) {
                'loyalty' => $service->createOrUpdateLoyaltyClass(Card::findOrFail($this->modelId)),
                'stamp' => $service->createOrUpdateGenericClass(StampCard::findOrFail($this->modelId)),
                'offer' => $service->createOrUpdateOfferClass(Voucher::findOrFail($this->modelId)),
            };
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Google Wallet class provisioning failed: ' . $e->getMessage(), [
                'type' => $this->type,
                'modelId' => $this->modelId,
            ]);

            // Re-throw on async queues for retry, but swallow on sync to avoid crashing the page
            if ($this->job && ! ($this->job->getConnectionName() === 'sync')) {
                throw $e;
            }
        }
    }
}
