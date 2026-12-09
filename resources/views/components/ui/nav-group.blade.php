{{-- 
 Reward Loyalty - Proprietary Software
 Copyright (c) 2025 NowSquare. All rights reserved.
 See LICENSE file for terms.

 Navigation Group Component

 Section label with collapsible children.
 Headers are small uppercase labels that organize — they do
 not compete with nav items for attention.
 Active child detection auto-opens the group.

 Chevron uses ease-spring for a satisfying snap into position.
 x-cloak on children prevents FOUC: items stay hidden until
 Alpine determines the correct open/closed state.

 Pattern reference: Linear, Stripe Dashboard, Vercel.
--}}

@props([
    'title',
    'icon' => null,
    'open' => false,
    'badgeLabel' => null,
    'badgeColor' => 'warning',
    'navGroupChild' => true,
])

<div x-data="{ 
    open: @js($open),
    hasActiveChild: false,
    init() {
        this.hasActiveChild = this.$el.querySelectorAll('[data-nav-active=true]').length > 0;
        if (this.hasActiveChild) {
            this.open = true;
        }
    }
}" class="group/nav-group nav-group">
    {{-- Section Label --}}
    <button 
        @click="open = !open"
        class="nav-group-label"
        :class="{ 
            'text-secondary-500 dark:text-secondary-400': hasActiveChild,
            'text-secondary-400 dark:text-secondary-500': !hasActiveChild 
        }">
        
        <span class="flex-1 text-left">
            {{ $title }}
        </span>
        
        @if($badgeLabel)
            <x-ui.badge 
                :variant="$badgeColor" 
                size="sm">
                {{ $badgeLabel }}
            </x-ui.badge>
        @endif
        
        <x-ui.icon 
            icon="chevron-right" 
            class="nav-group-chevron" 
            ::class="{ 'rotate-90': open }" />
    </button>

    {{-- Group Items — x-cloak prevents flash of collapsed-then-expanding.
         Alpine removes x-cloak after init() sets the correct open state,
         so the first paint is already correct. --}}
    <div 
        x-show="open" 
        x-collapse
        x-cloak
        class="mt-2 space-y-1">
        {{ $slot }}
    </div>
</div>
