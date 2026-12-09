<?php

declare(strict_types=1);

/**
 * Reward Loyalty - Proprietary Software
 * Copyright (c) 2025 NowSquare. All rights reserved.
 * See LICENSE file for terms.
 *
 * Partner Billing Page
 *
 * Assembles the partner's plan, subscription, feature, and limit data
 * into a single billing overview. Rendering adapts to the active billing
 * provider: manual mode shows plan info and limits, Stripe mode adds
 * subscription status, portal links, and upgrade options.
 */

namespace App\Http\Controllers\Partner;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingManager;
use App\Services\EntitlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BillingController extends Controller
{
    public function __construct(
        protected EntitlementService $entitlements,
        protected BillingManager $billing,
    ) {}

    /**
     * Display the partner billing page.
     */
    public function index(string $locale): View
    {
        $partner = auth('partner')->user();
        $summary = $this->entitlements->summary($partner);
        $provider = $this->billing->provider();

        // Collect all active plans for the comparison section
        $plans = collect(config('plans', []))
            ->filter(fn ($plan) => $plan['is_active'] ?? true)
            ->sortBy('sort_order');

        // Resolve portal URL (null for manual/null provider)
        $portalUrl = $provider->billingPortalUrl($partner);

        // Determine if the partner can self-service upgrade/change plan.
        // Requires: billing enabled + configured + self-service eligible.
        //
        // Self-service eligible means:
        //   - Partner has a stripe_id (existing Stripe customer), OR
        //   - Partner was self-registered (created_by is null).
        //     Cashier creates the Stripe customer during checkout.
        //
        // Admin-created/legacy partners without stripe_id remain
        // admin-managed — they see plan cards but no action buttons.
        //
        // We query created_by from the DB to avoid MissingAttributeException
        // when the auth session model doesn't have all columns loaded.
        $isAdminCreated = \App\Models\Partner::where('id', $partner->id)->value('created_by') !== null;
        $isSelfServiceEligible = ! empty($partner->stripe_id) || ! $isAdminCreated;

        $canUpgrade = $this->billing->isEnabled()
            && $this->billing->isConfigured()
            && $isSelfServiceEligible;

        // Whether the partner has an active subscription (drives button logic)
        $hasSubscription = $provider->hasSubscription($partner);

        return view('partner.billing.index', [
            'summary' => $summary,
            'billingEnabled' => $this->billing->isEnabled(),
            'billingConfigured' => $this->billing->isConfigured(),
            'providerName' => $this->billing->providerName(),
            'portalUrl' => $portalUrl,
            'canUpgrade' => $canUpgrade,
            'hasSubscription' => $hasSubscription,
            'plans' => $plans,
            'partner' => $partner,
        ]);
    }

    /**
     * Handle plan change requests.
     *
     * - Existing subscribers → redirected to Stripe billing portal
     *   (portal handles both upgrades and downgrades).
     * - New subscribers (no active subscription) → Stripe Checkout
     *   session for the requested higher-tier plan.
     */
    public function checkout(Request $request, string $locale): RedirectResponse
    {
        $partner = auth('partner')->user();
        $planKey = $request->input('plan');
        $billingUrl = route('partner.billing', ['locale' => $locale]);

        // Guard: billing must be enabled and configured
        if (! $this->billing->isEnabled() || ! $this->billing->isConfigured()) {
            return back()->with('error', trans('common.billing_contact_admin'));
        }

        // Guard: legacy/admin-created partners without stripe_id cannot self-service.
        // Self-registered partners (created_by = null) can start checkout;
        // Cashier creates the Stripe customer during the session.
        if (empty($partner->stripe_id)) {
            $isAdminCreated = \App\Models\Partner::where('id', $partner->id)->value('created_by') !== null;
            if ($isAdminCreated) {
                return back()->with('error', trans('common.billing_contact_admin'));
            }
        }

        // Guard: plan must exist and be active
        $plans = config('plans', []);
        if (! isset($plans[$planKey]) || ! ($plans[$planKey]['is_active'] ?? true)) {
            return back()->with('error', trans('common.billing_invalid_plan'));
        }

        // Guard: cannot select current plan
        if ($planKey === $partner->plan) {
            return back()->with('error', trans('common.billing_contact_admin'));
        }

        $provider = $this->billing->provider();

        // Existing subscriber: redirect to Stripe billing portal.
        // The portal handles both upgrades and downgrades natively.
        if ($provider->hasSubscription($partner)) {
            $portalUrl = $provider->billingPortalUrl($partner, $billingUrl);

            if ($portalUrl) {
                return redirect($portalUrl);
            }

            return back()->with('error', trans('common.billing_contact_admin'));
        }

        // New subscriber: only allow upgrades (higher sort_order)
        $currentPlan = $plans[$partner->plan] ?? null;
        $targetPlan = $plans[$planKey];
        $currentSort = $currentPlan['sort_order'] ?? 0;
        $targetSort = $targetPlan['sort_order'] ?? 0;

        if ($targetSort <= $currentSort) {
            return back()->with('error', trans('common.billing_contact_admin'));
        }

        // Create a Stripe Checkout session with locale-aware return URLs
        $interval = in_array($request->input('interval'), ['monthly', 'yearly']) ? $request->input('interval') : 'monthly';
        $checkoutUrl = $provider->checkoutUrl($partner, $planKey, $interval, $billingUrl);

        if (! $checkoutUrl) {
            return back()->with('error', trans('common.billing_checkout_unavailable'));
        }

        return redirect($checkoutUrl);
    }
}
