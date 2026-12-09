{{--
  Reward Loyalty - Proprietary Software
  Copyright (c) 2025 NowSquare. All rights reserved.
  See LICENSE file for terms.

  Enter Code — Member View

  Purpose:
  Members enter a 4-digit code (provided by staff) to redeem points
  for a loyalty card. One input, one submit. Clean and focused.

  Design philosophy:
  - Hero-centered layout matching the Referrals page aesthetic
  - Ambient background orbs, gradient title, floating card
  - Single-action focus: one input, one CTA, zero clutter
  - Monospace code input with generous sizing for easy entry
  - All strings translated
--}}

@extends('member.layouts.default')

@section('page_title', trans('common.enter_code') . config('default.page_title_delimiter') . config('default.app_name'))

@section('content')

{{-- Ambient Background --}}
<div class="fixed inset-0 -z-10 overflow-hidden pointer-events-none">
    <div class="absolute inset-0 bg-gradient-to-br from-secondary-50 via-amber-50/30 to-primary-50/20 dark:from-secondary-950 dark:via-amber-950/20 dark:to-primary-950/10"></div>
    <div class="absolute top-1/4 left-1/4 w-96 h-96 bg-amber-400/10 dark:bg-amber-500/5 rounded-full blur-3xl animate-float-orb-1"></div>
    <div class="absolute top-1/2 right-1/3 w-80 h-80 bg-primary-400/10 dark:bg-primary-500/5 rounded-full blur-3xl animate-float-orb-2"></div>
    <div class="absolute -top-40 left-1/2 -translate-x-1/2 w-[800px] h-[800px] bg-gradient-radial from-amber-200/20 via-transparent to-transparent dark:from-amber-500/10 blur-3xl"></div>
</div>

<div class="min-h-screen relative">
    <div class="max-w-xl mx-auto px-4 py-12 md:py-20">

        {{-- Hero Header --}}
        <div class="text-center space-y-4 animate-fade-in-up mb-10">
            <span class="text-xs font-semibold uppercase tracking-[0.2em] text-secondary-400 dark:text-secondary-500 block">{{ trans('common.redeem') }}</span>

            <h1 class="text-3xl md:text-5xl font-bold bg-gradient-to-r from-secondary-900 via-amber-700 to-primary-600 dark:from-white dark:via-amber-400 dark:to-primary-400 bg-clip-text text-transparent tracking-tight leading-tight">
                {{ trans('common.enter_code') }}
            </h1>

            <p class="text-base md:text-lg text-secondary-600 dark:text-secondary-400 max-w-md mx-auto leading-relaxed">
                {{ trans('common.enter_code_description') }}
            </p>
        </div>

        {{-- Card Context --}}
        @if(isset($card))
            <div class="text-center mb-6 animate-fade-in-up" style="animation-delay: 50ms;">
                <span class="inline-flex items-center gap-2 px-4 py-2 rounded-full bg-white dark:bg-secondary-900 border border-secondary-200 dark:border-secondary-800 text-sm">
                    <x-ui.icon icon="credit-card" class="w-4 h-4 text-amber-500" />
                    <span class="text-secondary-600 dark:text-secondary-400">{{ $card->name }}</span>
                </span>
            </div>
        @endif

        {{-- Flash Messages --}}
        <div class="mb-6">
            <x-forms.messages />
        </div>

        {{-- Code Entry Card --}}
        <div class="animate-fade-in-up" style="animation-delay: 100ms;">
            <div class="bg-white dark:bg-secondary-900 rounded-3xl shadow-xl shadow-secondary-900/5 dark:shadow-black/20 border border-secondary-100 dark:border-secondary-800 overflow-hidden">
                <div class="p-8 md:p-10">
                    <x-forms.form-open action="{{ route('member.code.enter.post') }}" method="POST" />

                    {{-- Code Input --}}
                    <div class="mb-8">
                        <input
                            type="text"
                            id="code"
                            name="code"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            maxlength="4"
                            placeholder="••••"
                            required
                            autofocus
                            class="w-full text-center text-5xl md:text-6xl font-bold font-mono tracking-[0.5em]
                                   bg-secondary-50/50 dark:bg-secondary-800/50
                                   border-2 border-secondary-200 dark:border-secondary-700
                                   rounded-2xl px-6 py-6
                                   text-secondary-900 dark:text-white
                                   placeholder:text-secondary-300 dark:placeholder:text-secondary-600
                                   focus:outline-none focus:ring-2 focus:ring-amber-500/20 dark:focus:ring-amber-400/20
                                   focus:border-amber-500 dark:focus:border-amber-500
                                   transition-all duration-200"
                        />
                    </div>

                    {{-- CTA Button --}}
                    <button type="submit"
                        class="w-full group relative overflow-hidden flex items-center justify-center gap-2.5 px-6 py-4
                               text-base font-semibold text-white
                               bg-gradient-to-r from-amber-600 to-primary-600 hover:from-amber-500 hover:to-primary-500
                               rounded-2xl shadow-lg shadow-primary-500/20 hover:shadow-xl hover:shadow-primary-500/30
                               focus:outline-none focus:ring-2 focus:ring-primary-500/20
                               transition-all duration-300 active:scale-[0.98]">
                        {{-- Shimmer --}}
                        <div class="absolute inset-0 -translate-x-full group-hover:translate-x-full transition-transform duration-1000 bg-gradient-to-r from-transparent via-white/15 to-transparent"></div>
                        <span class="relative flex items-center gap-2">
                            <x-ui.icon icon="check-circle" class="w-5 h-5" />
                            {{ trans('common.submit_code') }}
                        </span>
                    </button>

                    <x-forms.form-close />
                </div>
            </div>
        </div>

        {{-- Help Tip — Soft, Integrated --}}
        <div class="mt-8 animate-fade-in-up" style="animation-delay: 200ms;">
            <div class="flex items-start gap-3 px-2">
                <div class="w-8 h-8 rounded-xl bg-secondary-100 dark:bg-secondary-800 flex items-center justify-center shrink-0 mt-0.5">
                    <x-ui.icon icon="lightbulb" class="w-4 h-4 text-secondary-400" />
                </div>
                <div>
                    <h4 class="text-sm font-semibold text-secondary-700 dark:text-secondary-300 mb-1">
                        {{ trans('common.where_to_find_code') }}
                    </h4>
                    <p class="text-sm text-secondary-500 dark:text-secondary-400 leading-relaxed">
                        {{ trans('common.enter_code_help', ['expiry' => Carbon\CarbonInterval::minutes(config('default.code_to_redeem_points_valid_minutes'))->cascade()->forHumans(['parts' => 2])]) }}
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Input validation --}}
<script>
document.addEventListener('DOMContentLoaded', () => {
    const input = document.getElementById('code');
    if (!input) return;

    input.addEventListener('input', (e) => {
        let value = e.target.value.replace(/[^0-9]/g, '');
        e.target.value = value.slice(0, 4);
    });

    input.focus();
});
</script>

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
