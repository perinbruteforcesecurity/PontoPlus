{{--
Premium International Phone Input Component
iOS/Revolut-inspired phone number input with:
- Searchable country selector with flag icons
- Local number input with digits-only enforcement
- Hidden E.164 composition for form submission
- Dark mode, validation states, smooth transitions
- Localized country names via PHP intl

Stores: phone_prefix, phone_country, phone, phone_e164
--}}
<div {!! $class ? 'class="' . $class . '"' : '' !!}>
    {{-- Label Row --}}
    @if ($label)
        <div class="flex items-center gap-2 mb-2">
            <label class="text-sm font-medium text-secondary-700 dark:text-secondary-300 @error('phone') text-red-600 dark:text-red-400 @enderror @error('phone_e164') text-red-600 dark:text-red-400 @enderror">
                {!! $label !!}
            </label>
            @if ($help)
                <x-ui.help-popover>{!! $help !!}</x-ui.help-popover>
            @endif
        </div>
    @endif

    {{-- Phone Input Composite --}}
    <div
        id="{{ $id }}"
        x-data="phoneInput({
            phonePrefix: {{ json_encode($phonePrefix ?? '') }},
            phoneCountry: {{ json_encode($phoneCountry ?? '') }},
            phone: {{ json_encode($phone ?? '') }},
            phoneE164: {{ json_encode($phoneE164 ?? '') }},
            countries: {{ json_encode($countries) }},
        })"
        class="relative"
    >
        {{-- Hidden fields for form submission --}}
        <input type="hidden" name="phone_prefix" :value="phonePrefix">
        <input type="hidden" name="phone_country" :value="phoneCountry">
        <input type="hidden" name="phone_e164" :value="phoneE164">

        {{-- Combined Input Row --}}
        <div class="flex gap-2">
            {{-- Country Selector Button --}}
            <div class="relative flex-shrink-0" @click.away="dropdownOpen = false">
                <button
                    type="button"
                    @click="dropdownOpen = !dropdownOpen"
                    class="flex items-center gap-2 h-[46px] pl-3 pr-2.5
                           bg-white dark:bg-secondary-800/50
                           border border-secondary-200 dark:border-secondary-700
                           rounded-xl shadow-sm
                           hover:border-secondary-300 dark:hover:border-secondary-600
                           hover:shadow-md
                           focus:outline-none focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500
                           transition-all duration-200
                           @error('phone') !border-red-300 dark:!border-red-500/50 @enderror"
                >
                    {{-- Flag --}}
                    <template x-if="phoneCountry">
                        <span
                            class="w-5 h-5 rounded-full ring-1 ring-secondary-200 dark:ring-secondary-600 overflow-hidden inline-flex items-center justify-center fis"
                            :class="'fi-' + phoneCountry.toLowerCase()"
                        ></span>
                    </template>
                    <template x-if="!phoneCountry">
                        <span class="w-5 h-5 rounded-full bg-secondary-200 dark:bg-secondary-600 inline-flex items-center justify-center">
                            <x-ui.icon icon="globe" class="w-3 h-3 text-secondary-400 dark:text-secondary-500" />
                        </span>
                    </template>

                    {{-- Dial Code --}}
                    <span
                        class="text-sm font-medium tabular-nums min-w-[2rem] text-left"
                        :class="phonePrefix ? 'text-secondary-900 dark:text-white' : 'text-secondary-400 dark:text-secondary-500'"
                        x-text="phonePrefix ? '+' + phonePrefix : '+--'"
                    ></span>

                    {{-- Chevron --}}
                    <svg
                        class="w-4 h-4 text-secondary-400 transition-transform duration-200"
                        :class="{ 'rotate-180': dropdownOpen }"
                        fill="none" stroke="currentColor" viewBox="0 0 24 24"
                    >
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                    </svg>
                </button>

                {{-- Country Dropdown --}}
                <div
                    x-show="dropdownOpen"
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="opacity-0 -translate-y-2"
                    x-transition:enter-end="opacity-100 translate-y-0"
                    x-transition:leave="transition ease-in duration-150"
                    x-transition:leave-start="opacity-100 translate-y-0"
                    x-transition:leave-end="opacity-0 -translate-y-2"
                    class="absolute z-[9999] left-0 mt-2 w-72
                           bg-white dark:bg-secondary-800
                           border border-secondary-200 dark:border-secondary-700
                           rounded-xl shadow-xl shadow-secondary-200/50 dark:shadow-secondary-900/50
                           overflow-hidden"
                    style="display: none;"
                >
                    {{-- Search --}}
                    <div class="p-3 border-b border-secondary-100 dark:border-secondary-700">
                        <div class="relative">
                            <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-secondary-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                            <input
                                type="text"
                                x-model="countrySearch"
                                x-ref="countrySearchInput"
                                @click.stop
                                placeholder="{{ trans('common.search_country') }}"
                                class="w-full pl-9 pr-4 py-2.5 text-sm
                                       bg-secondary-50 dark:bg-secondary-700/50
                                       border border-secondary-200 dark:border-secondary-600
                                       rounded-xl text-secondary-900 dark:text-white
                                       placeholder:text-secondary-400 dark:placeholder:text-secondary-500
                                       focus:outline-none focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500
                                       transition-all"
                            >
                        </div>
                    </div>

                    {{-- Country List --}}
                    <div class="max-h-64 overflow-y-auto overscroll-contain">
                        <template x-if="filteredCountries.length === 0">
                            <div class="px-4 py-8 text-center text-sm text-secondary-400 dark:text-secondary-500">
                                {{ trans('common.no_results_found') }}
                            </div>
                        </template>
                        <template x-for="country in filteredCountries" :key="country.iso2">
                            <button
                                type="button"
                                @click.stop="selectCountry(country)"
                                class="w-full flex items-center gap-3 px-4 py-2.5 text-left text-sm
                                       hover:bg-secondary-50 dark:hover:bg-secondary-700/50
                                       focus:outline-none focus:bg-secondary-100 dark:focus:bg-secondary-700
                                       transition-colors duration-150"
                                :class="{ 'bg-primary-50/50 dark:bg-primary-500/5': phoneCountry === country.iso2 }"
                            >
                                {{-- Flag --}}
                                <span
                                    class="w-5 h-5 rounded-full ring-1 ring-secondary-200 dark:ring-secondary-600 overflow-hidden inline-flex items-center justify-center flex-shrink-0 fis"
                                    :class="'fi-' + country.iso2.toLowerCase()"
                                ></span>

                                {{-- Country Name --}}
                                <span
                                    class="flex-1 truncate"
                                    :class="phoneCountry === country.iso2
                                        ? 'text-primary-700 dark:text-primary-300 font-medium'
                                        : 'text-secondary-700 dark:text-secondary-300'"
                                    x-text="country.name"
                                ></span>

                                {{-- Dial Code --}}
                                <span
                                    class="text-xs tabular-nums text-secondary-400 dark:text-secondary-500 flex-shrink-0"
                                    x-text="'+' + country.dialCode"
                                ></span>

                                {{-- Checkmark --}}
                                <template x-if="phoneCountry === country.iso2">
                                    <svg class="w-4 h-4 text-primary-600 dark:text-primary-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                    </svg>
                                </template>
                            </button>
                        </template>
                    </div>
                </div>
            </div>

            {{-- Phone Number Input --}}
            <div class="relative flex-1 group">
                <input
                    type="tel"
                    name="phone"
                    :value="phone"
                    @input="onPhoneInput($event)"
                    maxlength="20"
                    inputmode="numeric"
                    pattern="[0-9]*"
                    placeholder="612345678"
                    autocomplete="tel-national"
                    class="w-full h-[46px] px-4
                           bg-white dark:bg-secondary-800/50
                           border border-secondary-200 dark:border-secondary-700
                           text-secondary-900 dark:text-white text-sm
                           rounded-xl shadow-sm
                           transition-all duration-200
                           hover:border-secondary-300 dark:hover:border-secondary-600 hover:shadow-md
                           focus:outline-none focus:bg-white dark:focus:bg-secondary-800
                           focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500
                           focus:shadow-md focus:shadow-primary-500/5
                           placeholder:text-secondary-400 dark:placeholder:text-secondary-500
                           tabular-nums
                           @error('phone') !border-red-300 dark:!border-red-500/50 focus:!border-red-500 focus:!ring-red-500/20 @enderror
                           @error('phone_e164') !border-red-300 dark:!border-red-500/50 focus:!border-red-500 focus:!ring-red-500/20 @enderror"
                    @if ($required) required @endif
                >

                {{-- Clear Button --}}
                <button
                    type="button"
                    x-show="phone && phone.length > 0"
                    x-cloak
                    @click="clearPhone()"
                    class="absolute inset-y-0 right-0 pr-3.5 flex items-center
                           text-secondary-400 hover:text-secondary-600 dark:hover:text-secondary-300
                           transition-colors"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
        </div>

    </div>

    {{-- Error / Help Text --}}
    <div class="flex mt-2">
        @error('phone')
            <p class="text-sm text-red-600 dark:text-red-400 flex items-center gap-1.5">
                <x-ui.icon icon="alert-circle" class="w-4 h-4 flex-shrink-0" />
                {{ $errors->first('phone') }}
            </p>
        @enderror
        @error('phone_prefix')
            <p class="text-sm text-red-600 dark:text-red-400 flex items-center gap-1.5">
                <x-ui.icon icon="alert-circle" class="w-4 h-4 flex-shrink-0" />
                {{ $errors->first('phone_prefix') }}
            </p>
        @enderror
        @error('phone_country')
            <p class="text-sm text-red-600 dark:text-red-400 flex items-center gap-1.5">
                <x-ui.icon icon="alert-circle" class="w-4 h-4 flex-shrink-0" />
                {{ $errors->first('phone_country') }}
            </p>
        @enderror
        @error('phone_e164')
            <p class="text-sm text-red-600 dark:text-red-400 flex items-center gap-1.5">
                <x-ui.icon icon="alert-circle" class="w-4 h-4 flex-shrink-0" />
                {{ $errors->first('phone_e164') }}
            </p>
        @enderror
    </div>
</div>

{{-- Alpine.js Component --}}
<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('phoneInput', (config) => ({
        phonePrefix: config.phonePrefix || '',
        phoneCountry: config.phoneCountry || '',
        phone: config.phone || '',
        phoneE164: config.phoneE164 || '',
        dropdownOpen: false,
        countrySearch: '',

        // Server-provided localized country list
        countries: config.countries || [],

        // E.164 max digits (ITU-T recommendation)
        MAX_E164_DIGITS: 15,

        init() {
            // Focus search when dropdown opens
            this.$watch('dropdownOpen', (value) => {
                if (value) {
                    this.$nextTick(() => this.$refs.countrySearchInput?.focus());
                } else {
                    this.countrySearch = '';
                }
            });
        },

        get filteredCountries() {
            if (!this.countrySearch) return this.countries;
            const q = this.countrySearch.toLowerCase();
            return this.countries.filter(c =>
                c.name.toLowerCase().includes(q) ||
                c.dialCode.includes(q) ||
                c.iso2.toLowerCase().includes(q)
            );
        },


        selectCountry(country) {
            this.phoneCountry = country.iso2;
            this.phonePrefix = country.dialCode;
            this.dropdownOpen = false;
            this.countrySearch = '';
            this.composeE164();
        },

        onPhoneInput(event) {
            // Strip everything except digits — no spaces, dashes, parens allowed
            let val = event.target.value.replace(/\D/g, '');

            // Enforce max digit length based on E.164 remaining capacity
            if (this.phonePrefix) {
                const maxLocal = this.MAX_E164_DIGITS - this.phonePrefix.length;
                if (maxLocal > 0 && val.length > maxLocal) {
                    val = val.substring(0, maxLocal);
                }
            } else if (val.length > 20) {
                val = val.substring(0, 20);
            }

            this.phone = val;
            event.target.value = val;
            this.composeE164();
        },

        clearPhone() {
            this.phone = '';
            this.phoneE164 = '';
        },

        composeE164() {
            if (this.phonePrefix && this.phone) {
                const digits = this.phone.replace(/\D/g, '');
                if (digits.length > 0) {
                    const combined = this.phonePrefix + digits;
                    // Only compose valid E.164 (max 15 digits)
                    if (combined.length <= this.MAX_E164_DIGITS) {
                        this.phoneE164 = '+' + combined;
                    } else {
                        this.phoneE164 = '';
                    }
                } else {
                    this.phoneE164 = '';
                }
            } else {
                this.phoneE164 = '';
            }
        }
    }));
});
</script>
