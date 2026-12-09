{{--
Wallet Search — Command Palette with Results List

A self-contained search experience for the member's wallet.
Desktop: Subtle search pill that opens a command-palette modal.
Mobile: Circle icon button → opens the same modal.

The modal shows a beautiful, scrollable list of matching cards.
Clicking a result navigates directly to that card's detail page.
No page-level filtering — all results are inside the modal.

Data source: reads [data-search-card] elements from the DOM.
Pattern reference: Raycast, Apple Spotlight.
--}}

{{-- ═══════════════════════════════════════════════════════════════════════
     DESKTOP: Search pill button (opens modal)
     ═══════════════════════════════════════════════════════════════════════ --}}
<button @click="$dispatch('open-wallet-search')"
    aria-label="{{ trans('common.search_cards') }}"
    aria-keyshortcuts="Meta+K Control+K"
    class="hidden md:inline-flex items-center gap-1.5 h-9 px-3 text-sm font-medium rounded-full 
           border border-transparent bg-transparent
           text-secondary-400 dark:text-secondary-500 
           hover:text-secondary-600 dark:hover:text-secondary-400 
           hover:bg-secondary-100 dark:hover:bg-secondary-800/50 
           hover:border-secondary-200 dark:hover:border-secondary-700
           transition-all duration-200 cursor-pointer active:scale-95">
    <x-ui.icon icon="search" class="w-3.5 h-3.5" />
</button>

{{-- ═══════════════════════════════════════════════════════════════════════
     MOBILE: Circle search icon button (opens modal)
     ═══════════════════════════════════════════════════════════════════════ --}}
<button @click="$dispatch('open-wallet-search')"
    aria-label="{{ trans('common.search_cards') }}"
    class="md:hidden inline-flex items-center justify-center w-9 h-9 rounded-full border transition-all duration-200
           text-secondary-600 dark:text-secondary-400 hover:text-secondary-900 dark:hover:text-white 
           border-secondary-200 dark:border-secondary-700 hover:border-secondary-300 dark:hover:border-secondary-600 
           hover:bg-secondary-50 dark:hover:bg-secondary-800/50 cursor-pointer active:scale-95">
    <x-ui.icon icon="search" class="w-4.5 h-4.5" />
</button>

{{-- ═══════════════════════════════════════════════════════════════════════
     SEARCH MODAL — Command palette with results list
     Teleported to body so it sits above everything.
     ═══════════════════════════════════════════════════════════════════════ --}}
<template x-teleport="body">
    <div x-data="walletSearchModal()"
         x-show="isOpen" x-cloak
         @open-wallet-search.window="open()"
         @keydown.meta.k.window.prevent="toggle()"
         @keydown.ctrl.k.window.prevent="toggle()"
         @keydown.escape.window="close()"
         role="dialog"
         aria-modal="true"
         aria-label="{{ trans('common.search_cards') }}"
         class="fixed inset-0 z-[60]">

        {{-- Backdrop --}}
        <div x-show="isOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            @click="close()"
            class="absolute inset-0 bg-secondary-900/50 dark:bg-black/60 backdrop-blur-sm"></div>

        {{-- Modal Panel --}}
        <div class="relative flex items-start justify-center pt-[10vh] sm:pt-[12vh] px-4">
            <div x-show="isOpen"
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="opacity-0 scale-95 -translate-y-4"
                x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                x-transition:leave="transition ease-in duration-150"
                x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                x-transition:leave-end="opacity-0 scale-95 -translate-y-4"
                @click.outside="close()"
                class="w-full max-w-xl bg-white dark:bg-secondary-900 rounded-2xl shadow-2xl shadow-secondary-900/20 dark:shadow-black/40 border border-secondary-200/80 dark:border-secondary-700/80 overflow-hidden">

                {{-- Search Input --}}
                <div class="relative border-b border-secondary-100 dark:border-secondary-800">
                    <x-ui.icon icon="search" class="absolute left-4 sm:left-5 top-1/2 -translate-y-1/2 w-5 h-5 text-secondary-400 dark:text-secondary-500 pointer-events-none" />
                    <input type="text"
                        x-ref="searchInput"
                        x-model="query"
                        @input="filter()"
                        @keydown.arrow-up.prevent="navigate('up')"
                        @keydown.arrow-down.prevent="navigate('down')"
                        @keydown.enter.prevent="selectResult()"
                        placeholder="{{ trans('common.search_cards') }}..."
                        aria-autocomplete="list"
                        class="w-full px-4 py-3.5 sm:py-4 pl-12 sm:pl-14 pr-20 bg-transparent text-secondary-900 dark:text-white placeholder:text-secondary-400 dark:placeholder:text-secondary-500 text-base focus:outline-none">
                    
                    {{-- Clear + Close --}}
                    <div class="absolute right-4 top-1/2 -translate-y-1/2 flex items-center gap-1.5">
                        <button x-show="query.length > 0" x-cloak
                            @click="clearSearch()"
                            aria-label="{{ trans('common.clear') }}"
                            class="p-1 rounded-md text-secondary-400 hover:text-secondary-600 dark:hover:text-secondary-300 hover:bg-secondary-100 dark:hover:bg-secondary-800 transition-all cursor-pointer">
                            <x-ui.icon icon="x" class="w-4 h-4" />
                        </button>
                        <kbd @click="close()" class="hidden sm:inline-flex px-1.5 py-0.5 rounded-md bg-secondary-100 dark:bg-secondary-800 text-[10px] font-mono text-secondary-400 dark:text-secondary-500 cursor-pointer hover:text-secondary-600 dark:hover:text-secondary-400 transition-colors border border-secondary-200/50 dark:border-secondary-700/50">ESC</kbd>
                    </div>
                </div>

                {{-- Results Container --}}
                <div x-ref="resultsContainer" class="max-h-[55vh] overflow-y-auto overscroll-contain" role="listbox">
                    
                    {{-- Default State: All cards grouped by type --}}
                    <div x-show="query.length === 0 && allItems.length > 0" class="p-2">
                        <template x-for="(group, gi) in groupedItems" :key="group.type">
                            <div class="mb-1 last:mb-0">
                                <div class="px-3 pt-2.5 pb-1.5">
                                    <span class="text-[11px] font-semibold uppercase tracking-wider text-secondary-400 dark:text-secondary-500" x-text="group.label"></span>
                                </div>
                                <template x-for="(item, i) in group.items" :key="item.url">
                                    <a :href="item.url"
                                       role="option"
                                       @mouseenter="selectedIndex = item._globalIndex"
                                       :aria-selected="selectedIndex === item._globalIndex"
                                       :class="selectedIndex === item._globalIndex ? 'bg-primary-50 dark:bg-primary-900/30' : 'hover:bg-secondary-50 dark:hover:bg-secondary-800/50'"
                                       class="flex items-center gap-3 px-3 py-2.5 rounded-xl transition-colors group/item cursor-pointer">
                                        
                                        {{-- Type Icon --}}
                                        <div class="w-9 h-9 rounded-xl flex items-center justify-center flex-shrink-0 transition-colors"
                                             :class="selectedIndex === item._globalIndex 
                                                ? 'bg-primary-100 dark:bg-primary-900/50' 
                                                : item.type === 'loyalty' ? 'bg-primary-50 dark:bg-primary-900/20' 
                                                : item.type === 'stamp' ? 'bg-green-50 dark:bg-green-900/20' 
                                                : 'bg-purple-50 dark:bg-purple-900/20'">
                                            <span class="text-sm"
                                                  :class="selectedIndex === item._globalIndex
                                                    ? 'text-primary-600 dark:text-primary-400'
                                                    : item.type === 'loyalty' ? 'text-primary-500 dark:text-primary-400'
                                                    : item.type === 'stamp' ? 'text-green-500 dark:text-green-400'
                                                    : 'text-purple-500 dark:text-purple-400'"
                                                  x-html="item.iconSvg"></span>
                                        </div>

                                        {{-- Content --}}
                                        <div class="flex-1 min-w-0">
                                            <div class="text-sm font-medium text-secondary-900 dark:text-white truncate" x-text="item.name"></div>
                                            <div class="text-xs text-secondary-400 dark:text-secondary-500 truncate mt-0.5" x-text="item.subtitle"></div>
                                        </div>

                                        {{-- Meta badge --}}
                                        <div x-show="item.meta" class="flex-shrink-0">
                                            <span class="text-[11px] font-medium tabular-nums px-2 py-0.5 rounded-full bg-secondary-100 dark:bg-secondary-800 text-secondary-500 dark:text-secondary-400" x-text="item.meta"></span>
                                        </div>

                                        {{-- Chevron --}}
                                        <div class="flex-shrink-0 opacity-0 transition-opacity"
                                             :class="selectedIndex === item._globalIndex ? 'opacity-100' : 'group-hover/item:opacity-50'">
                                            <x-ui.icon icon="chevron-right" class="w-4 h-4 text-secondary-400 dark:text-secondary-500" />
                                        </div>
                                    </a>
                                </template>
                            </div>
                        </template>
                    </div>

                    {{-- Search Results --}}
                    <div x-show="query.length > 0 && filtered.length > 0" x-cloak class="p-2">
                        <div class="px-3 pt-1 pb-1.5">
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-secondary-400 dark:text-secondary-500"
                                  x-text="filtered.length + ' ' + (filtered.length === 1 ? '{{ trans('common.result') }}' : '{{ trans('common.results') }}')"></span>
                        </div>
                        <template x-for="(item, index) in filtered" :key="item.url">
                            <a :href="item.url"
                               role="option"
                               @mouseenter="selectedIndex = index"
                               :aria-selected="selectedIndex === index"
                               :class="selectedIndex === index ? 'bg-primary-50 dark:bg-primary-900/30' : 'hover:bg-secondary-50 dark:hover:bg-secondary-800/50'"
                               class="flex items-center gap-3 px-3 py-2.5 rounded-xl transition-colors group/item cursor-pointer">
                                
                                {{-- Type Icon --}}
                                <div class="w-9 h-9 rounded-xl flex items-center justify-center flex-shrink-0 transition-colors"
                                     :class="selectedIndex === index 
                                        ? 'bg-primary-100 dark:bg-primary-900/50' 
                                        : item.type === 'loyalty' ? 'bg-primary-50 dark:bg-primary-900/20' 
                                        : item.type === 'stamp' ? 'bg-green-50 dark:bg-green-900/20' 
                                        : 'bg-purple-50 dark:bg-purple-900/20'">
                                    <span class="text-sm"
                                          :class="selectedIndex === index
                                            ? 'text-primary-600 dark:text-primary-400'
                                            : item.type === 'loyalty' ? 'text-primary-500 dark:text-primary-400'
                                            : item.type === 'stamp' ? 'text-green-500 dark:text-green-400'
                                            : 'text-purple-500 dark:text-purple-400'"
                                          x-html="item.iconSvg"></span>
                                </div>

                                {{-- Content (name is safe — escaped in highlight()) --}}
                                <div class="flex-1 min-w-0">
                                    <div class="text-sm font-medium text-secondary-900 dark:text-white truncate" x-html="highlight(item.name)"></div>
                                    <div class="text-xs text-secondary-400 dark:text-secondary-500 truncate mt-0.5" x-text="item.subtitle"></div>
                                </div>

                                {{-- Meta badge --}}
                                <div x-show="item.meta" class="flex-shrink-0">
                                    <span class="text-[11px] font-medium tabular-nums px-2 py-0.5 rounded-full bg-secondary-100 dark:bg-secondary-800 text-secondary-500 dark:text-secondary-400" x-text="item.meta"></span>
                                </div>

                                {{-- Chevron --}}
                                <div class="flex-shrink-0 opacity-0 transition-opacity"
                                     :class="selectedIndex === index ? 'opacity-100' : 'group-hover/item:opacity-50'">
                                    <x-ui.icon icon="chevron-right" class="w-4 h-4 text-secondary-400 dark:text-secondary-500" />
                                </div>
                            </a>
                        </template>
                    </div>

                    {{-- No Results --}}
                    <div x-show="query.length > 0 && filtered.length === 0" x-cloak class="px-4 py-8 text-center">
                        <div class="w-12 h-12 mx-auto mb-3 rounded-2xl bg-secondary-100 dark:bg-secondary-800 flex items-center justify-center">
                            <x-ui.icon icon="search-x" class="w-6 h-6 text-secondary-400 dark:text-secondary-500" />
                        </div>
                        <p class="text-sm font-medium text-secondary-500 dark:text-secondary-400">{{ trans('common.no_results_found') }}</p>
                        <p class="text-xs text-secondary-400 dark:text-secondary-500 mt-1">
                            {{ trans('common.try_different_search') }}
                        </p>
                    </div>

                    {{-- Empty Wallet --}}
                    <div x-show="allItems.length === 0" class="px-4 py-8 text-center">
                        <p class="text-sm text-secondary-400 dark:text-secondary-500">{{ trans('common.no_cards_yet') }}</p>
                    </div>
                </div>

                {{-- Footer hints --}}
                <div class="hidden sm:flex items-center justify-center gap-3 px-4 py-2.5 border-t border-secondary-100 dark:border-secondary-800 bg-secondary-50/50 dark:bg-secondary-950/50">
                    <span class="flex items-center gap-1 text-[10px] text-secondary-400 dark:text-secondary-600">
                        <kbd class="px-1 py-0.5 rounded bg-secondary-200/60 dark:bg-secondary-800 font-mono border border-secondary-300/30 dark:border-secondary-700/50">↑</kbd>
                        <kbd class="px-1 py-0.5 rounded bg-secondary-200/60 dark:bg-secondary-800 font-mono border border-secondary-300/30 dark:border-secondary-700/50">↓</kbd>
                        {{ trans('common.navigate') }}
                    </span>
                    <span class="flex items-center gap-1 text-[10px] text-secondary-400 dark:text-secondary-600">
                        <kbd class="px-1 py-0.5 rounded bg-secondary-200/60 dark:bg-secondary-800 font-mono border border-secondary-300/30 dark:border-secondary-700/50">↵</kbd>
                        {{ trans('common.open') }}
                    </span>
                    <span class="flex items-center gap-1 text-[10px] text-secondary-400 dark:text-secondary-600">
                        <kbd class="px-1.5 py-0.5 rounded bg-secondary-200/60 dark:bg-secondary-800 font-mono border border-secondary-300/30 dark:border-secondary-700/50">esc</kbd>
                        {{ trans('common.close') }}
                    </span>
                </div>
            </div>
        </div>
    </div>
</template>

@once
@push('scripts')
<script>
/**
 * Wallet Search Modal — Command Palette
 *
 * Reads card data from [data-search-card] DOM elements on open,
 * builds a searchable index, and renders matching items as a
 * navigable list inside the modal.
 *
 * Security: All card names from DOM are HTML-escaped before being
 * interpolated into the highlight() output. The highlight function
 * creates <mark> tags around matches only on sanitized text.
 *
 * Zero API calls. Zero external dependencies beyond Alpine.js.
 */
function walletSearchModal() {
    // SVG icons for each card type (inline, no Lucide dependency in JS)
    const icons = {
        loyalty: '<svg class="w-4.5 h-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>',
        stamp: '<svg class="w-4.5 h-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76Z"/><path d="m9 12 2 2 4-4"/></svg>',
        voucher: '<svg class="w-4.5 h-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/></svg>',
    };

    const typeLabels = {
        loyalty: '{{ trans("common.loyalty") }}',
        stamp: '{{ trans("common.stamp") }}',
        voucher: '{{ trans("common.voucher") }}',
    };

    /**
     * Escape HTML entities to prevent XSS.
     * Used on all business-controlled text before any HTML interpolation.
     */
    function escapeHtml(str) {
        const div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    /**
     * Format numbers in a meta string using the app's locale-aware formatter.
     * E.g. "142564 points" → "142,564 points"
     * Hooks into window.appFormatNumber() from localization.js.
     */
    function formatMeta(str) {
        if (!str || typeof window.appFormatNumber !== 'function') return str;
        return str.replace(/\d+/g, m => window.appFormatNumber(parseInt(m, 10)));
    }

    return {
        isOpen: false,
        query: '',
        allItems: [],
        filtered: [],
        selectedIndex: 0,

        /**
         * Gather card data from the DOM.
         * Each [data-search-card] element has data attributes:
         * - data-search-text: searchable text blob
         * - data-search-name: display name
         * - data-search-subtitle: contextual info (club, partner, etc.)
         * - data-search-type: loyalty|stamp|voucher
         * - data-search-url: link to detail page
         * - data-search-meta: balance/progress string
         */
        gatherItems() {
            const items = [];
            document.querySelectorAll('[data-search-card]').forEach(el => {
                items.push({
                    name: el.getAttribute('data-search-name') || '',
                    subtitle: el.getAttribute('data-search-subtitle') || '',
                    text: (el.getAttribute('data-search-text') || '').toLowerCase(),
                    type: el.getAttribute('data-search-type') || 'loyalty',
                    url: el.getAttribute('data-search-url') || '#',
                    meta: formatMeta(el.getAttribute('data-search-meta') || ''),
                    iconSvg: icons[el.getAttribute('data-search-type')] || icons.loyalty,
                });
            });
            this.allItems = items;
        },

        /** Grouped items for the "all cards" view (no query) */
        get groupedItems() {
            const groups = {};
            let globalIndex = 0;
            
            this.allItems.forEach(item => {
                if (!groups[item.type]) {
                    groups[item.type] = { 
                        type: item.type, 
                        label: typeLabels[item.type] || item.type, 
                        items: [] 
                    };
                }
                item._globalIndex = globalIndex++;
                groups[item.type].items.push(item);
            });
            
            // Order: loyalty → stamp → voucher
            const order = ['loyalty', 'stamp', 'voucher'];
            return order.filter(t => groups[t]).map(t => groups[t]);
        },

        open() {
            this.gatherItems();
            this.isOpen = true;
            this.query = '';
            this.filtered = [];
            this.selectedIndex = 0;
            this.$nextTick(() => this.$refs.searchInput?.focus());
        },

        toggle() {
            this.isOpen ? this.close() : this.open();
        },

        close() {
            this.isOpen = false;
        },

        filter() {
            this.selectedIndex = 0;
            const q = this.query.toLowerCase().trim();
            if (!q) {
                this.filtered = [];
                return;
            }
            this.filtered = this.allItems.filter(item => item.text.includes(q));
        },

        clearSearch() {
            this.query = '';
            this.filtered = [];
            this.selectedIndex = 0;
            this.$refs.searchInput?.focus();
        },

        navigate(direction) {
            const count = this.query ? this.filtered.length : this.allItems.length;
            if (count === 0) return;

            if (direction === 'up') {
                this.selectedIndex = this.selectedIndex > 0 ? this.selectedIndex - 1 : count - 1;
            } else {
                this.selectedIndex = this.selectedIndex < count - 1 ? this.selectedIndex + 1 : 0;
            }

            // Scroll into view
            this.$nextTick(() => {
                const container = this.$refs.resultsContainer;
                const items = container?.querySelectorAll('a[href]');
                items?.[this.selectedIndex]?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            });
        },

        selectResult() {
            const items = this.query ? this.filtered : this.allItems;
            if (items[this.selectedIndex]?.url) {
                window.location.href = items[this.selectedIndex].url;
            }
        },

        /**
         * Highlight matching text in card name.
         *
         * Security: The name is HTML-escaped BEFORE the regex replacement,
         * so business-controlled card names cannot inject markup.
         * The only HTML inserted is the <mark> wrapper we control.
         */
        highlight(name) {
            const safe = escapeHtml(name);
            if (!this.query) return safe;
            const q = escapeHtml(this.query).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const regex = new RegExp(`(${q})`, 'gi');
            return safe.replace(regex, '<mark class="bg-primary-100 dark:bg-primary-900/50 text-primary-700 dark:text-primary-300 rounded px-0.5">$1</mark>');
        },
    };
}
</script>
@endpush
@endonce
