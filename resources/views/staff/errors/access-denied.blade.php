{{--
Reward Loyalty - Proprietary Software
Copyright (c) 2026 NowSquare. All rights reserved.
See LICENSE file for terms.

Staff Access Denied Error Page

Purpose:
Shown when an authenticated staff member tries to access a loyalty card,
stamp card, or voucher that is not assigned to their staff account.
Provides a plain-language explanation instead of a generic 403 error.

Design:
- Extends the staff layout for consistent navigation
- Uses the same visual language as other error pages
- Clear, actionable messaging
- CTA to go back to staff dashboard
--}}
@extends('staff.layouts.default')

@section('page_title', trans('common.staff_access_denied_title') . config('default.page_title_delimiter') . config('default.app_name'))

@section('content')
<section class="flex items-center justify-center px-4 py-16 md:py-24">
    <div class="max-w-md w-full text-center">
        {{-- Error Code — Large, faded, typographic element --}}
        <p class="text-[120px] md:text-[160px] font-bold leading-none tracking-tight text-secondary-200 dark:text-secondary-800 select-none font-mono tabular-nums">
            403
        </p>

        {{-- Icon --}}
        <div class="flex justify-center mt-2 mb-6">
            <div class="w-14 h-14 rounded-2xl bg-secondary-100 dark:bg-secondary-800 flex items-center justify-center">
                <x-ui.icon icon="shield-off" class="w-7 h-7 text-secondary-400 dark:text-secondary-500" />
            </div>
        </div>

        {{-- Title --}}
        <h1 class="text-xl md:text-2xl font-bold text-secondary-900 dark:text-white tracking-tight mb-3">
            {{ trans('common.staff_access_denied_title') }}
        </h1>

        {{-- Description --}}
        <p class="text-sm text-secondary-500 dark:text-secondary-400 leading-relaxed mb-8 max-w-sm mx-auto">
            {{ trans('common.staff_access_denied_description') }}
        </p>

        {{-- CTA --}}
        <x-ui.button :href="route('staff.index')" variant="primary" size="md" icon="arrow-left">
            {{ trans('common.go_back_home') }}
        </x-ui.button>
    </div>
</section>
@stop
