{{--
Navigation Link Component

Primary-tinted active state with no borders.
The active item uses a warm, branded background tint
and primary text color — not a cold border indicator.

Icon micro-translates on hover for tactile responsiveness.
Transition uses ease-spring for organic motion that feels
physical rather than computed.

Inline Tailwind color classes are included alongside semantic
CSS classes to prevent FOUC — colors render on first paint,
transitions/hover layer on top via CSS.

Border radius: rounded-lg (8px) — the enterprise sweet spot.
Modern enough without being playful.

Pattern reference: Linear, Stripe Dashboard, Vercel.

@props
- active: boolean - Is this link active
- href: string - Link URL
- icon: string - Lucide icon
--}}

@props(['active' => false, 'href' => '#', 'icon' => null])
@aware(['navGroupChild' => false])

<a href="{{ $href }}" 
    {{ $attributes->merge(['class' => 'nav-link ' . ($active ? 'nav-link-active' : 'nav-link-default')]) }}
    @if($active) data-nav-active="true" @endif>
    
    @if($icon)
        <x-ui.icon 
            :icon="$icon"
            class="nav-link-icon {{ $active ? 'nav-link-icon-active text-primary-600 dark:text-primary-400' : 'nav-link-icon-default text-secondary-400 dark:text-secondary-500' }}" 
        />
    @endif
    
    <span class="nav-link-text {{ $active ? 'nav-link-text-active text-primary-700 dark:text-primary-300 font-semibold' : 'nav-link-text-default text-secondary-600 dark:text-secondary-400 font-medium' }}">
        {{ $slot }}
    </span>
</a>
