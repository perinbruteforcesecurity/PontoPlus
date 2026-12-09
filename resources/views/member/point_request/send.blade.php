{{--
  Reward Loyalty - Proprietary Software
  Copyright (c) 2025 NowSquare. All rights reserved.
  See LICENSE file for terms.

  Send Points — Member View

  Purpose:
  Two-state page:
  1. Owner view: Shows the shareable link for the member who created the request.
  2. Sender view: Form for another member to send points to the requester.

  Design philosophy:
  - Hero-centered layout matching the Referrals page aesthetic
  - Ambient background orbs, gradient title, floating card
  - Owner: prominent share section with copy interaction
  - Sender: clear form with point input and confirmation
  - All strings translated
--}}

@extends('member.layouts.default')

@section('page_title', ($memberOwnsRequestLink ? trans('common.share_link') : trans('common.send_points')) . config('default.page_title_delimiter') . config('default.app_name'))

@section('content')

{{-- Ambient Background --}}
<div class="fixed inset-0 -z-10 overflow-hidden pointer-events-none">
    <div class="absolute inset-0 bg-gradient-to-br from-secondary-50 via-emerald-50/30 to-primary-50/20 dark:from-secondary-950 dark:via-emerald-950/20 dark:to-primary-950/10"></div>
    <div class="absolute top-1/4 left-1/4 w-96 h-96 bg-emerald-400/10 dark:bg-emerald-500/5 rounded-full blur-3xl animate-float-orb-1"></div>
    <div class="absolute top-1/2 right-1/3 w-80 h-80 bg-primary-400/10 dark:bg-primary-500/5 rounded-full blur-3xl animate-float-orb-2"></div>
    <div class="absolute -top-40 left-1/2 -translate-x-1/2 w-[800px] h-[800px] bg-gradient-radial from-emerald-200/20 via-transparent to-transparent dark:from-emerald-500/10 blur-3xl"></div>
</div>

<div class="min-h-screen relative">
    <div class="max-w-xl mx-auto px-4 py-12 md:py-20">

        {{-- ═══════════════════════════════════════════════════════════════
             OWNER VIEW — Share link with others
             ═══════════════════════════════════════════════════════════════ --}}
        @if($memberOwnsRequestLink)

            {{-- Hero Header --}}
            <div class="text-center space-y-4 animate-fade-in-up mb-10">
                <span class="text-xs font-semibold uppercase tracking-[0.2em] text-secondary-400 dark:text-secondary-500 block">{{ trans('common.request_points') }}</span>

                <h1 class="text-3xl md:text-5xl font-bold bg-gradient-to-r from-secondary-900 via-emerald-700 to-primary-600 dark:from-white dark:via-emerald-400 dark:to-primary-400 bg-clip-text text-transparent tracking-tight leading-tight">
                    {{ trans('common.share_link') }}
                </h1>

                <p class="text-base md:text-lg text-secondary-600 dark:text-secondary-400 max-w-md mx-auto leading-relaxed">
                    {{ trans('common.member_owns_link_info') }}
                </p>
            </div>

            {{-- Card Preview --}}
            @if($pointRequest->card)
                <div class="mb-8 animate-fade-in-up" style="animation-delay: 50ms;">
                    <x-member.premium-card
                        :card="$pointRequest->card"
                        :member="null"
                        :flippable="false"
                        :links="false"
                        :show-qr="false"
                    />
                </div>
            @endif

            {{-- Share Card --}}
            <div class="animate-fade-in-up" style="animation-delay: 100ms;" x-data="{
                copied: false,
                async copyLink() {
                    const input = document.getElementById('request_link');
                    try {
                        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                            await navigator.clipboard.writeText(input.value);
                        } else {
                            const isDisabled = input.disabled;
                            if (isDisabled) input.disabled = false;
                            input.select();
                            document.execCommand('copy');
                            window.getSelection().removeAllRanges();
                            if (isDisabled) input.disabled = true;
                        }
                        this.copied = true;
                        setTimeout(() => this.copied = false, 2500);
                    } catch (err) {
                        console.error('Copy failed:', err);
                    }
                }
            }">
                <div class="bg-white dark:bg-secondary-900 rounded-3xl shadow-xl shadow-secondary-900/5 dark:shadow-black/20 border border-secondary-100 dark:border-secondary-800 overflow-hidden">
                    <div class="p-8 md:p-10 space-y-5">
                        {{-- Link Input --}}
                        <div class="relative group/link">
                            <label for="request_link" class="sr-only">{{ trans('common.link') }}</label>
                            <input
                                id="request_link"
                                type="text"
                                readonly
                                value="{{ $requestLink }}"
                                @click="copyLink()"
                                class="w-full px-4 py-4 bg-secondary-50/50 dark:bg-secondary-800/50
                                       border-2 border-secondary-200 dark:border-secondary-700
                                       rounded-2xl text-sm font-mono text-secondary-900 dark:text-white
                                       focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent
                                       transition-all duration-200 pr-12 cursor-pointer"
                            >
                            <div class="absolute right-4 top-1/2 -translate-y-1/2 pointer-events-none">
                                <x-ui.icon icon="copy" class="w-5 h-5 text-secondary-400" />
                            </div>
                        </div>

                        {{-- Copy Button --}}
                        <button
                            @click="copyLink()"
                            :class="copied && 'scale-95'"
                            class="w-full group relative overflow-hidden px-6 py-4
                                   bg-gradient-to-r from-emerald-600 to-primary-600 hover:from-emerald-500 hover:to-primary-500
                                   text-white font-semibold text-base
                                   rounded-2xl shadow-lg shadow-primary-500/20 hover:shadow-xl hover:shadow-primary-500/30
                                   transition-all duration-300 active:scale-95">
                            {{-- Shimmer --}}
                            <div class="absolute inset-0 -translate-x-full group-hover:translate-x-full transition-transform duration-1000 bg-gradient-to-r from-transparent via-white/15 to-transparent"></div>

                            <span class="relative flex items-center justify-center gap-2">
                                <x-ui.icon x-show="!copied" icon="link" class="w-5 h-5" />
                                <x-ui.icon x-cloak x-show="copied" icon="check" class="w-5 h-5" />
                                <span x-text="copied ? '{{ trans('common.copied') }}!' : '{{ trans('common.copy_link') }}'"></span>
                            </span>
                        </button>
                    </div>
                </div>
            </div>

            {{-- How It Works --}}
            <div class="mt-8 animate-fade-in-up" style="animation-delay: 200ms;">
                <div class="flex items-start gap-3 px-2">
                    <div class="w-8 h-8 rounded-xl bg-secondary-100 dark:bg-secondary-800 flex items-center justify-center shrink-0 mt-0.5">
                        <x-ui.icon icon="info" class="w-4 h-4 text-secondary-400" />
                    </div>
                    <div>
                        <h4 class="text-sm font-semibold text-secondary-700 dark:text-secondary-300 mb-1">
                            {{ trans('common.how_it_works') }}
                        </h4>
                        <p class="text-sm text-secondary-500 dark:text-secondary-400 leading-relaxed">
                            {{ trans('common.request_link_info') }}
                        </p>
                    </div>
                </div>
            </div>

        {{-- ═══════════════════════════════════════════════════════════════
             SENDER VIEW — Send points to requester
             ═══════════════════════════════════════════════════════════════ --}}
        @else

            {{-- Hero Header --}}
            <div class="text-center space-y-4 animate-fade-in-up mb-10">
                <span class="text-xs font-semibold uppercase tracking-[0.2em] text-secondary-400 dark:text-secondary-500 block">{{ trans('common.request_points') }}</span>

                <h1 class="text-3xl md:text-5xl font-bold bg-gradient-to-r from-secondary-900 via-emerald-700 to-primary-600 dark:from-white dark:via-emerald-400 dark:to-primary-400 bg-clip-text text-transparent tracking-tight leading-tight">
                    {{ trans('common.send_points') }}
                </h1>

                <p class="text-base md:text-lg text-secondary-600 dark:text-secondary-400 max-w-md mx-auto leading-relaxed">
                    {{ trans('common.send_points_request_info', ['memberName' => $pointRequest->member->name]) }}
                </p>
            </div>

            {{-- Card Preview --}}
            @if($pointRequest->card)
                <div class="mb-8 animate-fade-in-up" style="animation-delay: 50ms;">
                    <x-member.premium-card
                        :card="$pointRequest->card"
                        :member="null"
                        :flippable="false"
                        :links="false"
                        :show-qr="false"
                    />
                </div>
            @endif

            {{-- Flash Messages --}}
            <div class="mb-6">
                <x-forms.messages />
            </div>

            @if(!$memberHasPoints)
                {{-- No Points State --}}
                <div class="animate-fade-in-up" style="animation-delay: 100ms;">
                    <div class="bg-white dark:bg-secondary-900 rounded-3xl shadow-xl shadow-secondary-900/5 dark:shadow-black/20 border border-secondary-100 dark:border-secondary-800 overflow-hidden">
                        <div class="p-10 text-center space-y-4">
                            <div class="w-16 h-16 mx-auto rounded-2xl bg-amber-50 dark:bg-amber-900/20 flex items-center justify-center">
                                <x-ui.icon icon="triangle-alert" class="w-8 h-8 text-amber-500 dark:text-amber-400" />
                            </div>
                            <p class="text-sm text-secondary-600 dark:text-secondary-400 leading-relaxed max-w-sm mx-auto">
                                {{ trans('common.member_has_no_points_to_send_msg') }}
                            </p>
                        </div>
                    </div>
                </div>
            @else
                {{-- Points Balance Script --}}
                <script>
                const cardBalances = @json($cardBalances);

                window.addEventListener('load', function () {
                    const pointsInput = document.getElementById('points');
                    const cardSelect = document.querySelector('select[name="card_id"]');
                    const hiddenCardInput = document.querySelector('input[type="hidden"][name="card_id"]');

                    function updatePointsInput(cardId) {
                        const maxPoints = cardBalances[cardId];
                        if (maxPoints !== undefined) {
                            pointsInput.setAttribute('max', maxPoints);
                            pointsInput.placeholder = "{{ trans('common.send_points_placeholder') }} (1 - " + window.appFormatNumber(maxPoints) + ")";
                            if (parseInt(pointsInput.value) > maxPoints) {
                                pointsInput.value = maxPoints;
                            }
                        }
                    }

                    if (cardSelect) {
                        cardSelect.addEventListener('change', function () {
                            updatePointsInput(this.value);
                        });
                        cardSelect.dispatchEvent(new Event('change'));
                    } else if (hiddenCardInput) {
                        updatePointsInput(hiddenCardInput.value);
                    }
                });
                </script>

                {{-- Send Points Form --}}
                <div class="animate-fade-in-up" style="animation-delay: 100ms;">
                    <div class="bg-white dark:bg-secondary-900 rounded-3xl shadow-xl shadow-secondary-900/5 dark:shadow-black/20 border border-secondary-100 dark:border-secondary-800 overflow-hidden">
                        <div class="p-8 md:p-10">
                            <x-forms.form-open
                                action="{{ route('member.request.points.send.post', ['request_identifier' => $pointRequest->unique_identifier]) }}"
                                method="POST"
                            />
                            @csrf

                            <div class="space-y-5 mb-8">
                                @if(count($memberCardsOptions) > 1)
                                    <x-forms.select
                                        name="card_id"
                                        :label="trans('common.select_card')"
                                        :options="$memberCardsOptions"
                                        required="true"
                                    />
                                @else
                                    <input type="hidden" name="card_id" value="{{ key($memberCardsOptions) }}">
                                @endif

                                <x-forms.input
                                    name="points"
                                    :label="trans('common.points')"
                                    type="number"
                                    inputmode="numeric"
                                    icon="coins"
                                    min="1"
                                    step="1"
                                    placeholder="{{ trans('common.send_points_placeholder') }}"
                                    required
                                />

                                <div class="flex items-start p-4 bg-secondary-50/50 dark:bg-secondary-800/30 rounded-xl border border-secondary-100 dark:border-secondary-700/50">
                                    <x-forms.checkbox
                                        name="confirm"
                                        :checked="false"
                                        :label="trans('common.confirm_send_points')"
                                    />
                                </div>
                            </div>

                            {{-- Submit --}}
                            <button type="submit" disabled id="submitButton"
                                class="w-full group relative overflow-hidden flex items-center justify-center gap-2.5 px-6 py-4
                                       text-base font-semibold text-white
                                       bg-gradient-to-r from-emerald-600 to-primary-600 hover:from-emerald-500 hover:to-primary-500
                                       rounded-2xl shadow-lg shadow-primary-500/20 hover:shadow-xl hover:shadow-primary-500/30
                                       focus:outline-none focus:ring-2 focus:ring-primary-500/20
                                       transition-all duration-300 active:scale-[0.98]
                                       disabled:opacity-50 disabled:cursor-not-allowed disabled:shadow-none disabled:hover:from-emerald-600 disabled:hover:to-primary-600">
                                {{-- Shimmer --}}
                                <div class="absolute inset-0 -translate-x-full group-hover:translate-x-full transition-transform duration-1000 bg-gradient-to-r from-transparent via-white/15 to-transparent"></div>
                                <span class="relative flex items-center gap-2">
                                    <x-ui.icon icon="send" class="w-5 h-5" />
                                    {{ trans('common.send_points') }}
                                </span>
                            </button>

                            {{-- Submit Validation --}}
                            <script>
                            window.addEventListener('load', function () {
                                const submitButton = document.getElementById('submitButton');
                                const pointsInput = document.getElementById('points');
                                const confirmCheckbox = document.querySelector('input[type="checkbox"][id^="confirm"]')
                                    || document.querySelector('input[name="confirm"][type="checkbox"]');

                                function updateSubmitState() {
                                    if (!submitButton || !pointsInput || !confirmCheckbox) return;

                                    const pointsValue = parseInt(pointsInput.value, 10);
                                    const maxPoints = parseInt(pointsInput.getAttribute('max'), 10) || Infinity;
                                    const isConfirmed = confirmCheckbox.checked;
                                    const hasValidPoints = !isNaN(pointsValue) && pointsValue >= 1 && pointsValue <= maxPoints;

                                    submitButton.disabled = !(isConfirmed && hasValidPoints);
                                }

                                if (confirmCheckbox) {
                                    confirmCheckbox.addEventListener('change', updateSubmitState);
                                }
                                if (pointsInput) {
                                    pointsInput.addEventListener('input', updateSubmitState);
                                }

                                updateSubmitState();
                            });
                            </script>

                            <x-forms.form-close />
                        </div>
                    </div>
                </div>
            @endif
        @endif
    </div>
</div>

{{-- Ambient Animations --}}
@push('styles')
<style>
@keyframes float-orb-1 {
    0%, 100% { transform: translate(0, 0) scale(1); opacity: 0.3; }
    33% { transform: translate(30px, -40px) scale(1.1); opacity: 0.4; }
    66% { transform: translate(-20px, -60px) scale(0.9); opacity: 0.5; }
}
@keyframes float-orb-2 {
    0%, 100% { transform: translate(0, 0) scale(1); opacity: 0.25; }
    33% { transform: translate(-40px, 30px) scale(1.15); opacity: 0.35; }
    66% { transform: translate(25px, -45px) scale(0.85); opacity: 0.45; }
}
.animate-float-orb-1 { animation: float-orb-1 20s ease-in-out infinite; }
.animate-float-orb-2 { animation: float-orb-2 25s ease-in-out infinite; animation-delay: 3s; }
.bg-gradient-radial { background: radial-gradient(circle, var(--tw-gradient-stops)); }
</style>
@endpush

@stop