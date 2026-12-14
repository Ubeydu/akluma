{{--
    Income per (currency, period). One row per stored declaration, each with its own Save
    and Remove forms because a form cannot nest and the delete needs its own method
    override, then one add form. Nothing here converts between periods; see
    dev-notes/codebase-notes/income-share-period-matching.md.
--}}
<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('income_section_title') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('income_section_description') }}
        </p>
    </header>

    @php
        $incomes = auth()->user()->incomes;
    @endphp

    @if ($incomes->isNotEmpty())
        <div class="mt-6 space-y-4">
            @foreach ($incomes as $income)
                @php
                    $rowHasDecimals = \App\Helpers\CurrencyHelper::hasDecimalPlaces($income->currency);
                    [$rowWhole, $rowCents] = array_pad(explode('.', (string) $income->amount, 2), 2, '00');
                    $rowId = strtolower($income->currency.'-'.$income->period);
                @endphp
                {{-- At rest a row is read-only: label, formatted amount, Edit. Edit reveals the
                     inputs with Save, Remove and Cancel, so a stored row never looks like a
                     pending action. --}}
                <div class="rounded-md border border-gray-200 p-3" x-data="{ editing: false }">
                    <div x-show="!editing" class="flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <span class="block text-sm font-medium text-gray-700">
                                {{ __('income_row_label', ['currency' => $income->currency, 'period' => __('income_period_'.$income->period)]) }}
                            </span>
                            <span class="block text-sm font-semibold text-gray-900">
                                {{ \App\Helpers\MoneyFormatHelper::formatAmount((float) $income->amount, $income->currency) }}
                            </span>
                        </div>
                        <x-secondary-button class="shrink-0" @click="editing = true">{{ __('Edit') }}</x-secondary-button>
                    </div>

                    <div x-show="editing" x-cloak>
                        <span class="block text-sm font-medium text-gray-700">
                            {{ __('income_row_label', ['currency' => $income->currency, 'period' => __('income_period_'.$income->period)]) }}
                        </span>

                        {{-- The inputs live in the store form; the buttons sit on their own line below
                             and point at their form through the form attribute, so the layout never
                             depends on how the two forms wrap. --}}
                        <form id="income-store-{{ $rowId }}" method="post" action="{{ localizedRoute('localized.profile.income.store') }}" class="mt-2 flex items-center gap-1">
                            @csrf
                            <input type="hidden" name="currency" value="{{ $income->currency }}">
                            <input type="hidden" name="period" value="{{ $income->period }}">

                            <x-input-label for="income-{{ $rowId }}-whole" :value="__('income_field_amount')" class="sr-only" />
                            <x-text-input
                                id="income-{{ $rowId }}-whole"
                                name="amount_whole"
                                type="text"
                                inputmode="numeric"
                                pattern="\d+"
                                oninput="this.value = this.value.replace(/\D/g, '');"
                                :value="$rowWhole"
                                class="block w-32"
                                required
                            />
                            @if ($rowHasDecimals)
                                <span class="text-lg">.</span>
                                <x-text-input
                                    id="income-{{ $rowId }}-cents"
                                    name="amount_cents"
                                    type="text"
                                    inputmode="numeric"
                                    pattern="\d{1,2}"
                                    oninput="this.value = this.value.replace(/\D/g, '').slice(0, 2);"
                                    onblur="if (this.value === '') this.value = '00';"
                                    :value="$rowCents"
                                    class="block w-12"
                                    required
                                />
                            @endif
                        </form>

                        <form id="income-destroy-{{ $rowId }}" method="post" action="{{ localizedRoute('localized.profile.income.destroy') }}">
                            @csrf
                            @method('delete')
                            <input type="hidden" name="currency" value="{{ $income->currency }}">
                            <input type="hidden" name="period" value="{{ $income->period }}">
                        </form>

                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-primary-button form="income-store-{{ $rowId }}">{{ __('Save') }}</x-primary-button>
                            <x-danger-button form="income-destroy-{{ $rowId }}">{{ __('income_remove') }}</x-danger-button>
                            <x-secondary-button @click="document.getElementById('income-store-{{ $rowId }}').reset(); editing = false">{{ __('Cancel') }}</x-secondary-button>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <form id="income-add-form" method="post" action="{{ localizedRoute('localized.profile.income.store') }}" class="mt-6 space-y-4">
        @csrf

        <div class="grid grid-cols-2 gap-4">
            <div>
                <x-input-label for="income_currency" :value="__('income_field_currency')" />
                <x-currency-picker id="income_currency" class="mt-1 w-full" :selected="old('currency', auth()->user()->currency)" />
            </div>

            <div>
                <x-input-label for="income_period" :value="__('income_field_period')" />
                <select
                    id="income_period"
                    name="period"
                    class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-xs cursor-pointer"
                >
                    @foreach (\App\Services\IncomePercentageService::PERIODS as $period)
                        <option value="{{ $period }}" @selected(old('period', 'months') === $period)>{{ __('income_period_'.$period) }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div>
            <x-input-label for="income_amount_whole" :value="__('income_field_amount')" />
            <div class="mt-1 flex items-center gap-1">
                <x-text-input
                    id="income_amount_whole"
                    name="amount_whole"
                    type="text"
                    inputmode="numeric"
                    pattern="\d+"
                    oninput="this.value = this.value.replace(/\D/g, '');"
                    :value="old('amount_whole')"
                    class="block w-32"
                    required
                />
                <span id="income_amount_separator" class="text-lg">.</span>
                <x-text-input
                    id="income_amount_cents"
                    name="amount_cents"
                    type="text"
                    inputmode="numeric"
                    pattern="\d{1,2}"
                    oninput="this.value = this.value.replace(/\D/g, '').slice(0, 2);"
                    onblur="if (this.value === '') this.value = '00';"
                    :value="old('amount_cents', '00')"
                    class="block w-12"
                />
            </div>
            <x-currency-decimals-note id="income_decimals_note" :currency="old('currency', auth()->user()->currency)" />
            <x-input-error class="mt-2" :messages="$errors->get('currency')" />
            <x-input-error class="mt-2" :messages="$errors->get('period')" />
            <x-input-error class="mt-2" :messages="$errors->get('amount_whole')" />
            <x-input-error class="mt-2" :messages="$errors->get('amount_cents')" />
        </div>

        <div>
            <x-primary-button>{{ __('income_add') }}</x-primary-button>
        </div>
    </form>

    <script>
        // The cents box is disabled and cleared, not merely hidden, for a currency with no
        // decimals: a hidden input still submits, and the server rejects cents on XOF and XAF.
        (function () {
            const cents = document.getElementById('income_amount_cents');
            const separator = document.getElementById('income_amount_separator');
            const note = document.getElementById('income_decimals_note');

            // currency is { code, decimals, note }, as the picker's currency-picked event carries it.
            const syncCents = (currency) => {
                const hasDecimals = currency.decimals;
                cents.disabled = !hasDecimals;
                cents.required = hasDecimals;
                if (!hasDecimals) {
                    cents.value = '';
                } else if (cents.value === '') {
                    cents.value = '00';
                }
                cents.classList.toggle('hidden', !hasDecimals);
                separator.classList.toggle('hidden', !hasDecimals);
                note.textContent = currency.note;
                note.classList.toggle('hidden', currency.note === '');
            };

            document.getElementById('income-add-form').addEventListener('currency-picked', (event) => syncCents(event.detail));
            syncCents(@js([
                'decimals' => \App\Helpers\CurrencyHelper::hasDecimalPlaces(old('currency', auth()->user()->currency)),
                'note' => \App\Helpers\CurrencyHelper::decimalsNote(old('currency', auth()->user()->currency)) ?? '',
            ]));
        })();
    </script>
</section>
