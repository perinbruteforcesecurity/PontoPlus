<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * StripeWebhookController
 *
 * Handles incoming Stripe webhook events via Laravel Cashier.
 * Extends Cashier's WebhookController for standard event handling
 * and adds custom logic for subscription state changes that need
 * to be reflected in the partner's local plan data.
 *
 * Security:
 * - Rejects all requests when STRIPE_WEBHOOK_SECRET is not configured.
 *   Without the secret, Cashier skips signature verification entirely,
 *   meaning anyone can send fake events. This override ensures the
 *   endpoint is always safe, even if the route is publicly reachable.
 * - When the secret IS set, Cashier's parent handles signature verification.
 *
 * Plan sync:
 * - After Cashier processes a subscription event, this controller
 *   reads the resulting Cashier subscription row from the DB to
 *   determine whether a plan sync is safe.
 * - Only syncs when a valid local subscription exists with an active
 *   or trialing status. Failed, expired, or deleted subscriptions
 *   never grant a plan upgrade.
 * - This ensures the EntitlementService (which reads $partner->plan)
 *   reflects the subscription the partner actually paid for.
 *
 * Important: Cashier resolves the billable model via
 * Cashier::$customerModel, which AppServiceProvider sets to Partner::class.
 *
 * @see https://stripe.com/docs/webhooks
 */

namespace App\Http\Controllers\Billing;

use App\Models\Partner;
use App\Services\Billing\StripeBillingProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Http\Controllers\WebhookController as CashierWebhookController;

class StripeWebhookController extends CashierWebhookController
{
    /**
     * Stripe statuses that allow plan sync.
     *
     * Only these statuses indicate a subscription the partner has
     * actually paid for (or is trialing). All others are failures,
     * incomplete attempts, or ended subscriptions that must not
     * grant plan access.
     */
    private const SYNCABLE_STATUSES = [
        \Stripe\Subscription::STATUS_ACTIVE,
        \Stripe\Subscription::STATUS_TRIALING,
    ];

    /**
     * Handle a Stripe webhook call.
     *
     * Overrides parent to enforce webhook secret presence. Without this,
     * Cashier accepts all requests when cashier.webhook.secret is null.
     */
    public function handleWebhook(Request $request)
    {
        if (empty(config('cashier.webhook.secret'))) {
            abort(403, 'Webhook endpoint is disabled: STRIPE_WEBHOOK_SECRET is not configured.');
        }

        return parent::handleWebhook($request);
    }

    /**
     * Handle customer subscription created event.
     *
     * Fired when a new subscription is created via Checkout.
     * Cashier creates the local subscription record; we then check
     * the resulting DB state to determine if a plan sync is safe.
     */
    protected function handleCustomerSubscriptionCreated(array $payload)
    {
        $response = parent::handleCustomerSubscriptionCreated($payload);

        $this->syncPartnerPlanFromSubscriptionState($payload);

        return $response;
    }

    /**
     * Handle customer subscription updated event.
     *
     * Fired on renewals, plan changes, and status transitions.
     * Parent returns null for incomplete_expired subscriptions (it deletes
     * the subscription and returns early). We must not declare a return
     * type that conflicts with that behavior.
     *
     * The plan sync reads from the DB after Cashier processes, so
     * deleted subscriptions (incomplete_expired) will not have a row
     * and will be correctly skipped.
     */
    protected function handleCustomerSubscriptionUpdated(array $payload)
    {
        $response = parent::handleCustomerSubscriptionUpdated($payload);

        $this->syncPartnerPlanFromSubscriptionState($payload);

        return $response;
    }

    /**
     * Handle customer subscription deleted event.
     *
     * When a subscription is fully cancelled (past grace period),
     * Cashier marks it as cancelled. The EntitlementService reads
     * this state and restricts creation accordingly.
     *
     * We do NOT downgrade the plan column here — the partner keeps
     * their tier label but access is restricted by billing state.
     * If the admin wants to change their plan, they do it manually.
     */
    protected function handleCustomerSubscriptionDeleted(array $payload)
    {
        return parent::handleCustomerSubscriptionDeleted($payload);
    }

    /**
     * Handle a successful webhook call.
     *
     * This is the catch-all for any webhook events that don't have
     * a specific handler method. Returns 200 OK to prevent Stripe
     * from retrying.
     */
    protected function missingMethod($parameters = [])
    {
        return $this->successMethod();
    }

    /**
     * Sync the partner's plan based on the current Cashier subscription state.
     *
     * This is the critical bridge between "Stripe processed the payment"
     * and "the app knows the partner is now on tier X".
     *
     * Safety rules:
     * 1. Reads the Cashier subscription row from the DB, not the payload.
     *    Cashier may have deleted it (incomplete_expired) or changed it.
     * 2. Only syncs when the local subscription has a syncable status
     *    (active or trialing). All other statuses are blocked.
     * 3. Reverse-maps the stripe_price from the DB row (not the payload)
     *    to a plan tier via config('default.stripe_prices').
     * 4. Updates partners.plan and syncs meta permissions.
     */
    private function syncPartnerPlanFromSubscriptionState(array $payload): void
    {
        $stripeCustomerId = $payload['data']['object']['customer'] ?? null;

        if (! $stripeCustomerId) {
            return;
        }

        // Find the partner by stripe_id
        $partner = Partner::where('stripe_id', $stripeCustomerId)->first();

        if (! $partner) {
            Log::warning('Stripe webhook: no partner found for customer', [
                'stripe_customer_id' => $stripeCustomerId,
            ]);

            return;
        }

        // Read the subscription from the DB after Cashier processed it.
        // If Cashier deleted it (incomplete_expired), this is null.
        $subscription = $partner->subscription(StripeBillingProvider::SUBSCRIPTION_NAME);

        if (! $subscription) {
            Log::info('Stripe webhook: no local subscription after processing, skipping plan sync', [
                'partner_id' => $partner->id,
                'stripe_customer_id' => $stripeCustomerId,
            ]);

            return;
        }

        // Only sync for active/trialing subscriptions.
        // Past-due, cancelled, incomplete, paused, unpaid — all blocked.
        if (! in_array($subscription->stripe_status, self::SYNCABLE_STATUSES, true)) {
            Log::info('Stripe webhook: subscription status not syncable, skipping plan sync', [
                'partner_id' => $partner->id,
                'stripe_status' => $subscription->stripe_status,
            ]);

            return;
        }

        // Reverse-map the Stripe Price ID from the DB row to a plan tier
        $stripePriceId = $subscription->stripe_price;

        if (! $stripePriceId) {
            return;
        }

        $newPlanKey = $this->resolvePlanFromPriceId($stripePriceId);

        if (! $newPlanKey) {
            Log::warning('Stripe webhook: unknown price ID, cannot map to plan tier', [
                'stripe_price_id' => $stripePriceId,
                'partner_id' => $partner->id,
            ]);

            return;
        }

        // Only update if the plan actually changed
        if ($partner->plan === $newPlanKey) {
            return;
        }

        $oldPlan = $partner->plan;
        $partner->plan = $newPlanKey;
        $partner->save();

        // Sync meta permissions to match the new plan tier
        $partner->syncMetaFromPlan();

        Log::info('Stripe webhook: partner plan synced', [
            'partner_id' => $partner->id,
            'old_plan' => $oldPlan,
            'new_plan' => $newPlanKey,
            'stripe_price_id' => $stripePriceId,
        ]);
    }

    /**
     * Reverse-map a Stripe Price ID to a plan tier key.
     *
     * Searches through config('default.stripe_prices') to find which
     * tier + interval matches the given price ID.
     *
     * @return string|null The plan key (e.g. 'tier2') or null if not found.
     */
    private function resolvePlanFromPriceId(string $priceId): ?string
    {
        $stripePrices = config('default.stripe_prices', []);

        foreach ($stripePrices as $tierKey => $intervals) {
            foreach ($intervals as $interval => $configuredPriceId) {
                if ($configuredPriceId === $priceId) {
                    return $tierKey;
                }
            }
        }

        return null;
    }
}
