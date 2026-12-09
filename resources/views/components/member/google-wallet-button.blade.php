{{--
Reward Loyalty - Proprietary Software
Copyright (c) 2025 NowSquare. All rights reserved.
See LICENSE file for terms.

Google Wallet "Add to Wallet" Button Component

Renders the official Google Wallet save button when three conditions are met:
1. System flag:         config('default.feature_google_wallet')
2. Partner permission:  partner->meta['google_wallet_permission']
3. Per-card toggle:     model->meta['google_wallet_enabled']

Button behavior depends on member state:
- Logged in + enrolled:     direct save URL (skinny JWT, object already provisioned)
- Logged in + not enrolled: links to auto-enroll endpoint that enrolls, provisions, and redirects
- Not logged in:            links to login page (with return URL back to this card)

Safe to include unconditionally. Renders nothing when any condition fails.

Usage:
  <x-member.google-wallet-button :model="$card" type="loyalty" />
  <x-member.google-wallet-button :model="$stampCard" type="stamp" />
  <x-member.google-wallet-button :model="$voucher" type="offer" />
--}}

@php
    $showButton = false;
    $buttonUrl = null;

    // Gate 1: System feature flag
    if (config('default.feature_google_wallet')) {
        // Gate 2: Partner permission
        $partner = $model->partner ?? $model->creator ?? null;
        if ($partner && ($partner->meta['google_wallet_permission'] ?? false)) {
            // Gate 3: Per-card toggle
            if ($model->meta['google_wallet_enabled'] ?? false) {
                $showButton = true;

                // Always route through the controller endpoint.
                // For authenticated members: provisions class + object synchronously, then redirects to Google.
                // For guests: sets 'from.member' and redirects to login; after login the flow continues.
                $buttonUrl = route('member.google-wallet.save', [
                    'type' => $type,
                    'model_id' => $model->id,
                ]);
            }
        }
    }
@endphp

@if($showButton && $buttonUrl)
    @php
        // Resolve locale-specific official Google SVG.
        // Try full locale first (e.g., fr_FR -> frfr.svg), then language-only (fr.svg), then English fallback.
        $appLocale = strtolower(str_replace('_', '', app()->getLocale())); // fr_FR -> frfr
        $langCode = explode('_', app()->getLocale())[0];                  // fr_FR -> fr
        $svgDir = 'images/integrations/google-wallet/localized';
        $buttonSvg = "{$svgDir}/en.svg"; // fallback
        foreach ([$appLocale, $langCode] as $candidate) {
            $candidatePath = "{$svgDir}/{$candidate}.svg";
            if (file_exists(public_path($candidatePath))) {
                $buttonSvg = $candidatePath;
                break;
            }
        }
    @endphp
    <div {{ $attributes->merge(['class' => 'flex justify-center']) }}>
        <a href="{{ $buttonUrl }}"
           aria-label="{{ trans('common.add_to_google_wallet') }}"
           class="inline-flex items-center transition-transform hover:scale-[1.02] active:scale-[0.98]">
            <img src="{{ asset($buttonSvg) }}"
                 alt="{{ trans('common.add_to_google_wallet') }}"
                 width="283"
                 height="50"
                 loading="lazy" />
        </a>
    </div>
@endif
