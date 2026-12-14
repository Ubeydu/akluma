{{--
    Match my bank (#1024): the button, the Premium lock and the check dialog, on both piggy
    bank pages and the vault page. The saver types the real account balance and picks who
    gets the difference; PiggyBankController::accountCheck() works it out and opens that piggy
    bank's page with its usual Add Money or Take Out dialog. Nothing here moves money.

    $options  the piggy banks to choose from, each from PiggyBank::matchMyBankOption()
    $openId   the piggy bank whose page this is, picked from the start; null on the vault page,
              where nothing is picked and the pick decides the currency
    $vault    the vault whose total the figure is compared with, or null
    $tone     'card' on a piggy bank's money card, 'vault' on the vault page's green tile
--}}
@php
    $openId ??= null;
    $vault ??= null;
    $tone ??= 'card';
    $feature = \App\Enums\Feature::MatchMyBank;
    $canUse = auth()->user()->canUse($feature);
    $hasPremium = \App\Helpers\PremiumHelper::includes(auth()->user());
    $checkErrors = $errors->accountCheck;
    $oldPick = old('piggy_bank_id');
    $picked = $checkErrors->any() && collect($options)->contains('id', (int) $oldPick) ? (int) $oldPick : $openId;
    $onVaultPage = $openId === null;
@endphp

<div class="mb-4"
     data-account-check
     x-data="{
         showAccountCheck: @js($canUse && $checkErrors->any()),
         showAccountCheckLock: false,
         options: @js(collect($options)->keyBy('id')),
         picked: @js($picked),
         openId: @js($openId),
         figuresUrl: @js($canUse ? localizedRoute('localized.account-check.options', $onVaultPage ? ['vault_id' => $vault?->id] : ['piggy_bank_id' => $openId]) : null),
         opening: false,
         balance: @js($checkErrors->any() ? (string) old('balance', '') : ''),
         refused: @js($checkErrors->any() ? (string) old('balance', '') : null),
         tooMuch: @js(__('account_check.too_much')),
         tooMuchAll: @js(__('account_check.too_much_all')),
         which: @js(__('account_check.which')),
         matchedText: @js(__('account_check.matched')),
         addTo: @js(__('account_check.add_to')),
         takeFrom: @js(__('account_check.take_from')),

         get option() {
             return this.options[this.picked] ?? null;
         },

         {{-- The page's figures go stale once money moves without a reload or in another tab, so
              the dialog reads them fresh each time it opens. The rows are fixed at render, so
              fresh figures are merged in and a row the server no longer lists keeps its own.
              If the read fails the dialog opens anyway: the save refuses an out-of-date total. --}}
         async openCheck() {
             if (this.opening) {
                 return;
             }
             this.opening = true;
             {{-- A figure typed before closing was the bank as it was then; against fresh totals it would mislead --}}
             this.balance = '';
             this.refused = null;
             try {
                 const response = await fetch(this.figuresUrl, { headers: { Accept: 'application/json' } });
                 if (response.ok) {
                     const fresh = {};
                     (await response.json()).options.forEach((choice) => { fresh[choice.id] = choice; });
                     this.options = { ...this.options, ...fresh };
                     if (this.picked !== null && ! fresh[this.picked]) {
                         this.picked = fresh[this.openId] ? this.openId : null;
                     }
                 }
             } catch (error) {
             } finally {
                 this.opening = false;
                 this.showAccountCheck = true;
             }
         },

         {{-- The typing rule and the formatter live in resources/js/amount-input.js (#1139) --}}
         get hasDecimals() {
             return ! this.option || this.option.has_decimals;
         },

         clean(value) {
             return window.aklumaAmount.clean(value, this.hasDecimals);
         },

         format(minor) {
             return window.aklumaAmount.format(minor / 100, this.option.currency, this.option.has_decimals);
         },

         {{-- The typed figure in hundredths, read from its digits so no float is involved --}}
         get typedMinor() {
             if (! this.option || ! /^\d+(\.\d{0,2})?$/.test(this.balance)) {
                 return null;
             }
             const parts = this.balance.split('.');
             return parseInt(parts[0], 10) * 100 + parseInt(((parts[1] || '') + '00').slice(0, 2), 10);
         },

         get echo() {
             return this.typedMinor === null ? '' : this.format(this.typedMinor);
         },

         {{-- What has to come out for the two to match, in hundredths; zero or less when money goes in --}}
         get takeOutMinor() {
             return this.typedMinor === null ? 0 : this.option.total_minor - this.typedMinor;
         },

         {{-- A piggy bank cannot give up more than it holds. Only those compared with the same total count. --}}
         cannot(choice) {
             return Boolean(this.option) && choice.currency === this.option.currency && this.takeOutMinor > choice.balance_minor;
         },

         {{-- The list's heading says what will happen: an add, a take out, or nothing known yet --}}
         get heading() {
             if (this.typedMinor === null || this.takeOutMinor === 0) {
                 return this.which;
             }
             return (this.takeOutMinor > 0 ? this.takeFrom : this.addTo).replace(':amount', this.format(Math.abs(this.takeOutMinor)));
         },

         {{-- The typed figure equals what Akluma holds: nothing to move, so the dialog says so and offers only Close --}}
         get matched() {
             return Boolean(this.option) && this.typedMinor !== null && this.takeOutMinor === 0;
         },

         get blocked() {
             return Boolean(this.option) && this.cannot(this.option);
         },

         {{-- The same two sentences accountCheck() answers with, shown before Check is tapped --}}
         get warning() {
             if (! this.blocked) {
                 return '';
             }
             const anotherCan = Object.values(this.options).some((choice) => choice.currency === this.option.currency && ! this.cannot(choice));
             return (anotherCan ? this.tooMuch : this.tooMuchAll)
                 .replace(':amount', this.format(this.takeOutMinor))
                 .replace(':total', this.option.total)
                 .replace(':name', this.option.name)
                 .replace(':balance', this.option.balance);
         }
     }">

    <button type="button"
            @click="{{ $canUse ? 'openCheck()' : 'showAccountCheckLock = true' }}"
            class="flex w-full min-h-[52px] items-center gap-2.5 rounded-xl px-3 py-2 text-left cursor-pointer {{ $tone === 'vault' ? 'bg-green-50 ring-4 ring-green-300/40 hover:bg-white' : 'border-[1.5px] border-blue-300 bg-white ring-4 ring-blue-500/15 hover:bg-blue-50' }}">
        <span class="flex size-[34px] shrink-0 items-center justify-center rounded-[10px] bg-blue-100">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-5 text-blue-700" aria-hidden="true">
                <path d="M3 10l9-6 9 6" /><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8" /><path d="M3 21h18" />
            </svg>
        </span>
        <span class="flex grow flex-col items-start gap-1">
            <span class="flex flex-wrap items-center gap-2 self-stretch">
                <span class="text-base font-semibold {{ $tone === 'vault' ? 'text-green-900' : 'text-blue-900' }}">{{ __('account_check.button') }}</span>
                @unless($hasPremium)
                    <x-feature-badge :feature="$feature" class="px-2" />
                @endunless
            </span>
            {{-- Under the name: the name, the chip and the arrow do not fit one row on a phone --}}
            <x-premium.included :feature="$feature" as="chip" />
        </span>
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="size-[18px] shrink-0 {{ $tone === 'vault' ? 'text-green-900' : 'text-blue-900' }}" aria-hidden="true">
            <path d="M9 6l6 6-6 6" />
        </svg>
    </button>

    @unless($canUse)
        <template x-if="showAccountCheckLock">
            <x-confirmation-dialog show="showAccountCheckLock">
                <x-slot:title>
                    <span class="flex items-center justify-center gap-2.5">
                        <span class="flex size-14 items-center justify-center rounded-2xl bg-blue-100">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="size-7 text-blue-700" aria-hidden="true">
                                <path d="M3 10l9-6 9 6" /><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8" /><path d="M3 21h18" />
                            </svg>
                        </span>
                        <span class="flex size-[34px] items-center justify-center rounded-full bg-indigo-600">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-[18px] text-white" aria-hidden="true">
                                <rect x="5" y="11" width="14" height="10" rx="2" /><path d="M8 11V8a4 4 0 0 1 8 0v3" />
                            </svg>
                        </span>
                        <span class="flex size-14 items-center justify-center rounded-2xl bg-green-100">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" class="size-7 text-green-700" aria-hidden="true">
                                <path d="M19 5c-1.5 0-2.8 1.4-3 2-3.5-1.5-11-.3-11 5 0 1.8 0 3 2 4.5V20h4v-2h3v2h4v-4c1-.5 1.7-1 2-2h2v-4h-2c0-1-.5-1.5-1-2V5z" /><circle cx="16" cy="11" r="0.6" />
                            </svg>
                        </span>
                    </span>
                    <span class="mt-4 flex flex-col items-center gap-2">
                        <x-feature-badge :feature="$feature" class="px-2.5" />
                        <span class="text-center text-xl font-semibold text-gray-900">{{ __('account_check.button') }}</span>
                    </span>
                </x-slot>

                <x-slot:content>
                    <ul class="flex flex-col gap-3 text-left">
                        <li class="flex items-center gap-3">
                            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-gray-100">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-5 text-gray-700" aria-hidden="true">
                                    <rect x="2" y="6" width="20" height="12" rx="2" /><path d="M6 10h.01M10 10h.01M14 10h.01M18 10h.01M7 14h10" />
                                </svg>
                            </span>
                            <span class="text-base text-gray-800">{{ __('account_check.lock_line_1') }}</span>
                        </li>
                        <li class="flex items-center gap-3">
                            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-gray-100">
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-5 text-gray-700" aria-hidden="true">
                                    <path d="M8 6v8M4 10h8M14 18h7" />
                                </svg>
                            </span>
                            <span class="text-base text-gray-800">{{ __('account_check.lock_line_2') }}</span>
                        </li>
                    </ul>
                </x-slot:content>

                <x-slot:actions>
                    <div class="flex flex-col items-center gap-3">
                        <x-premium.offer weight="button" class="w-full" />
                        <button type="button"
                                @click="showAccountCheckLock = false"
                                class="min-h-11 px-4 text-[15px] font-medium text-gray-500 hover:text-gray-700 cursor-pointer">
                            {{ __('account_check.not_now') }}
                        </button>
                    </div>
                </x-slot:actions>
            </x-confirmation-dialog>
        </template>
    @else
        {{-- The dialog's fields and its Check button sit in different parts of the dialog component, so they join this form by id --}}
        <form id="account-check-form" method="POST" action="{{ localizedRoute('localized.account-check') }}">
            @csrf
        </form>

        <template x-if="showAccountCheck">
            <x-confirmation-dialog show="showAccountCheck">
                <x-slot:title>
                    <span class="flex flex-col items-center gap-2">
                        <span class="flex size-[52px] items-center justify-center rounded-2xl bg-blue-100">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="size-7 text-blue-700" aria-hidden="true">
                                <path d="M3 10l9-6 9 6" /><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8" /><path d="M3 21h18" />
                            </svg>
                        </span>
                        @unless($onVaultPage)
                            <span class="text-center text-xl font-semibold text-gray-900">{{ __('account_check.title') }}</span>
                        @endunless
                        @if($vault)
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-gray-100 px-3 py-1 text-sm text-gray-700">{{ $vault->name }}</span>
                        @else
                            <span class="text-center text-sm text-gray-600">{{ __('account_check.only_this') }}</span>
                        @endif
                    </span>
                </x-slot>

                <x-slot:content>
                    <div class="flex gap-4 text-left {{ $onVaultPage ? 'flex-col-reverse' : 'flex-col' }}">
                        {{-- The balance: first on a piggy bank's page, second on the vault page, where the pick decides its currency --}}
                        <div class="flex flex-col gap-2">
                            @if($onVaultPage)
                                <p class="flex items-center gap-2" :class="option ? '' : 'opacity-45'">
                                    <span class="flex size-[26px] items-center justify-center rounded-full text-sm font-bold text-white" :class="option ? 'bg-blue-600' : 'bg-gray-400'">2</span>
                                    <span class="text-base font-semibold text-gray-900">{{ __('account_check.title') }}</span>
                                </p>
                            @endif

                            <div class="flex h-[60px] items-center rounded-xl px-3.5"
                                 :class="option ? 'border-2 border-blue-500' : 'border-[1.5px] border-dashed border-gray-300 bg-gray-50'">
                                <label for="account-check-balance" class="sr-only">{{ __('account_check.balance_label') }}</label>
                                <input id="account-check-balance"
                                       form="account-check-form"
                                       name="balance"
                                       type="text"
                                       required
                                       autocomplete="off"
                                       maxlength="13"
                                       x-model="balance"
                                       @input="balance = window.aklumaAmount.field($event.target, hasDecimals)"
                                       @keydown.enter="if (! option || typedMinor === null || blocked || matched) $event.preventDefault()"
                                       :inputmode="option && ! option.has_decimals ? 'numeric' : 'decimal'"
                                       :disabled="! option"
                                       :placeholder="option ? (option.has_decimals ? '0.00' : '0') : @js(__('account_check.pick_first'))"
                                       @unless($onVaultPage) x-init="$nextTick(() => $el.focus())" @endunless
                                       class="w-full border-0 bg-transparent p-0 pr-2 font-bold text-gray-900 focus:ring-0 disabled:text-gray-500"
                                       :class="option ? 'text-2xl' : 'text-base font-normal'" />
                                <span class="text-sm text-gray-400" x-show="option" x-text="option?.currency"></span>
                            </div>

                            <p class="text-center text-base font-semibold text-blue-900" x-show="echo" x-text="echo" aria-live="polite"></p>
                            <p class="text-xs text-gray-500" x-show="option?.decimals_note" x-text="option?.decimals_note"></p>

                            <p class="text-sm text-red-600" role="alert" x-show="warning" x-text="warning"></p>
                            <p class="rounded-lg bg-green-50 px-3 py-2.5 text-sm font-medium text-green-800" role="status" x-show="matched" x-text="matchedText.replace(':amount', echo)"></p>

                            {{-- The server's answer to the last Continue, until the figure is changed or the line above says the same --}}
                            @if($checkErrors->has('balance'))
                                <p class="text-sm text-red-600" role="alert" x-show="! warning && balance === refused">{{ $checkErrors->first('balance') }}</p>
                            @endif
                        </div>

                        {{-- Who gets the difference; hidden when the figures match, since nobody gets anything --}}
                        <div class="flex flex-col gap-2.5" x-show="! matched">
                            @if($onVaultPage)
                                <p class="flex items-center gap-2">
                                    <span class="flex size-[26px] items-center justify-center rounded-full bg-blue-600 text-sm font-bold text-white">1</span>
                                    <span class="text-base font-semibold text-gray-900" x-text="heading">{{ __('account_check.which') }}</span>
                                </p>
                            @else
                                {{-- With one piggy bank there is nothing to choose, so the heading shows only once it says what will happen --}}
                                <p class="flex items-center gap-2 text-gray-700"
                                   @if(count($options) === 1) x-show="typedMinor !== null && takeOutMinor !== 0" @endif>
                                    {{-- Down into the piggy bank for an add, up out of it for a take out --}}
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-5 shrink-0" aria-hidden="true"
                                         x-show="typedMinor !== null && takeOutMinor !== 0"
                                         :class="takeOutMinor > 0 ? 'rotate-180' : ''">
                                        <path d="M12 4v14M6 12l6 6 6-6" />
                                    </svg>
                                    <span class="text-[15px] font-semibold" x-text="heading">{{ __('account_check.which') }}</span>
                                </p>
                            @endif

                            @foreach($options as $option)
                                @php $single = ! $onVaultPage && count($options) === 1; @endphp
                                <label class="flex items-center gap-3 rounded-xl p-3 {{ $single ? 'bg-gray-50' : 'cursor-pointer' }}"
                                       @unless($single) :class="[picked === {{ $option['id'] }} ? 'border-2 border-blue-600 bg-blue-50' : 'border-[1.5px] border-gray-200', cannot(options[{{ $option['id'] }}]) ? 'opacity-60' : '']" @endunless>
                                    @if($single)
                                        <input type="hidden" form="account-check-form" name="piggy_bank_id" value="{{ $option['id'] }}" />
                                    @else
                                        <input type="radio"
                                               form="account-check-form"
                                               name="piggy_bank_id"
                                               value="{{ $option['id'] }}"
                                               :checked="picked === {{ $option['id'] }}"
                                               @change="picked = {{ $option['id'] }}; balance = clean(balance)"
                                               class="size-5 border-gray-300 text-blue-600 focus:ring-blue-500" />
                                    @endif
                                    <span class="flex size-9 shrink-0 items-center justify-center rounded-[10px] {{ $option['type'] === 'classic' ? 'bg-pink-100' : 'bg-indigo-100' }}">
                                        @if($option['type'] === 'classic')
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="size-5 text-pink-600" aria-hidden="true">
                                                <ellipse cx="12" cy="6" rx="7" ry="3" /><path d="M5 6v6c0 1.7 3.1 3 7 3s7-1.3 7-3V6" /><path d="M5 12v6c0 1.7 3.1 3 7 3s7-1.3 7-3v-6" />
                                            </svg>
                                        @else
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="size-5 text-indigo-600" aria-hidden="true">
                                                <rect x="3" y="5" width="18" height="16" rx="2" /><path d="M3 10h18M8 3v4M16 3v4" />
                                            </svg>
                                        @endif
                                    </span>
                                    <span class="flex min-w-0 grow flex-col">
                                        <span class="truncate text-base font-semibold text-gray-900">{{ $option['name'] }}</span>
                                        <span class="text-sm text-gray-600" x-text="options[{{ $option['id'] }}].balance">{{ $option['balance'] }}</span>
                                        <span class="text-xs font-medium text-red-700" x-show="cannot(options[{{ $option['id'] }}])">{{ __('account_check.not_enough') }}</span>
                                    </span>
                                    @if(! $single && $option['id'] === $openId)
                                        {{-- Marks the piggy bank whose page this is --}}
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-5 shrink-0 text-blue-600" aria-hidden="true">
                                            <path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z" /><circle cx="12" cy="10" r="2.5" />
                                        </svg>
                                    @endif
                                </label>
                            @endforeach

                            @if($checkErrors->has('piggy_bank_id'))
                                <p class="text-sm text-red-600" role="alert">{{ $checkErrors->first('piggy_bank_id') }}</p>
                            @endif
                        </div>
                    </div>
                </x-slot:content>

                <x-slot:actions>
                    <div class="flex flex-col items-center gap-3">
                        {{-- The dialog already compared the figures, so this opens the piggy bank's own Add Money or Take Out dialog --}}
                        <button type="submit"
                                form="account-check-form"
                                x-show="! matched"
                                :disabled="! option || typedMinor === null || blocked"
                                class="inline-flex w-[220px] min-h-11 items-center justify-center gap-2 rounded-md border border-transparent bg-green-600 px-4 py-2 text-xs font-semibold uppercase tracking-widest text-white hover:bg-green-700 focus:bg-green-700 focus:outline-none focus:ring-2 focus:ring-green-500 focus:ring-offset-2 active:bg-green-800 disabled:bg-gray-300 cursor-pointer disabled:cursor-not-allowed">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" class="size-4" aria-hidden="true">
                                <path d="M5 12h14M13 6l6 6-6 6" />
                            </svg>
                            {{ __('account_check.continue') }}
                        </button>
                        <x-secondary-button x-on:click="showAccountCheck = false" class="w-[220px] min-h-11 justify-center">
                            <span x-text="matched ? @js(__('Close')) : @js(__('Cancel'))">{{ __('Cancel') }}</span>
                        </x-secondary-button>
                    </div>
                </x-slot:actions>
            </x-confirmation-dialog>
        </template>
    @endunless
</div>
