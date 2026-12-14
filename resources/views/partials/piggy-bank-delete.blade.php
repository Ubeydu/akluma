{{--
    The last block of a piggy bank's detail page (#839): the owner deletes the piggy bank for
    good, in any status, after typing its name. Both detail pages include it. The button
    stays disabled until the typed name matches, ignoring case, spaces at either end and the
    difference between İ, I, ı and i, and DeletePiggyBankRequest::comparable() checks the
    same on the server. A refused name comes back with the
    dialog open and the error under the field.

    On a shared piggy bank the dialog also lists everyone else who loses it, with what each
    put in, and offers the handover while there is a member to take it over: the link closes
    the dialog and goes to the sharing card, whose Leave button does the handover.

    The balance warning uses the figure the page is showing when the dialog opens, read from
    the money card's total (#money-card-total on the scheduled page, #money-total on the
    classic one), which each page keeps current after a money move. So money added or a
    saving ticked since the page loaded is in the warning without a reload. A move made in
    another tab is not, until this page is reloaded.
--}}
@can('delete', $piggyBank)
    @php
        $deleteVariant = $piggyBank->isClassic() ? 'classic' : 'scheduled';
        $deleteBalance = $piggyBank->balance;
        $deleteBalanceWarning = $deleteBalance > 0
            ? __('piggy_bank_delete_balance_warning', ['amount' => \App\Helpers\MoneyFormatHelper::format($deleteBalance, $piggyBank->currency)])
            : '';
        $deleteVault = $piggyBank->vault;
        // Only the classic page passes these two, and only a classic piggy bank can be shared
        $deleteStakeholders = $deletionStakeholders ?? collect();
        $deleteNextOwner = $sharing['nextOwner'] ?? null;
    @endphp

    <div id="piggy-bank-delete"
         class="mt-8 pt-6 border-t border-gray-200"
         x-data="{
            showConfirmDelete: @js($errors->has('confirm_name')),
            typedName: @js((string) old('confirm_name', '')),
            name: @js($piggyBank->name),
            balanceWarning: @js($deleteBalanceWarning),
            balanceTemplate: @js(__('piggy_bank_delete_balance_warning', ['amount' => ':amount'])),
            zeroBalance: @js(\App\Helpers\MoneyFormatHelper::format(0, $piggyBank->currency)),
            refreshBalanceWarning() {
                const shown = document.getElementById('money-card-total') ?? document.getElementById('money-total');
                if (! shown) {
                    return;
                }
                const amount = shown.textContent.trim();
                this.balanceWarning = amount === this.zeroBalance ? '' : this.balanceTemplate.replace(':amount', () => amount);
            },
            comparable(value) {
                return value.trim().replace(/[İIı]/g, 'i').toLowerCase().replace(/\u0307/g, '');
            },
            get nameMatches() {
                return this.comparable(this.typedName) === this.comparable(this.name);
            },
         }">
        <h3 class="text-base font-medium text-red-700">{{ __('piggy_bank_delete_title') }}</h3>
        <p class="mt-1 text-sm text-gray-600 max-w-xl">{{ __('piggy_bank_delete_text_'.$deleteVariant) }}</p>

        <x-danger-button
            type="button"
            @click="refreshBalanceWarning(); showConfirmDelete = true; $nextTick(() => $refs.confirmName.focus())"
            class="mt-4 w-[200px] sm:w-auto justify-center sm:justify-start"
        >
            {{ __('piggy_bank_delete_title') }}
        </x-danger-button>

        <x-confirmation-dialog :show="'showConfirmDelete'">
            <x-slot:title>
                {{ __('piggy_bank_delete_dialog_title', ['name' => $piggyBank->name]) }}
            </x-slot>

            <x-slot:content>
                <div class="space-y-3 text-sm text-left">
                    <div id="piggy-bank-delete-balance" x-cloak x-show="balanceWarning" x-text="balanceWarning" class="rounded-md bg-amber-50 border-l-4 border-amber-400 p-3 text-amber-800">{{ $deleteBalanceWarning }}</div>

                    <p class="text-gray-600">
                        {{ $deleteVault
                            ? __('piggy_bank_delete_consequence_'.$deleteVariant.'_vault', ['vault' => $deleteVault->name])
                            : __('piggy_bank_delete_consequence_'.$deleteVariant) }}
                    </p>

                    <p class="text-gray-600">{{ __('piggy_bank_delete_statistics') }}</p>

                    @if($deleteStakeholders->isNotEmpty())
                        <div id="piggy-bank-delete-shared" class="text-gray-600">
                            <p>{{ __('piggy_bank_delete_shared_heading') }}</p>
                            @foreach($deleteStakeholders as $stakeholder)
                                <p>
                                    {{ $stakeholder['putIn'] > 0
                                        ? __('piggy_bank_delete_shared_line_money', ['name' => $stakeholder['user']->name, 'amount' => \App\Helpers\MoneyFormatHelper::format($stakeholder['putIn'], $piggyBank->currency)])
                                        : __('piggy_bank_delete_shared_line_empty', ['name' => $stakeholder['user']->name]) }}
                                </p>
                            @endforeach
                            @if($deleteNextOwner)
                                <p id="piggy-bank-delete-handover" class="mt-3">
                                    {!! __('piggy_bank_delete_handover', [
                                        'name' => e($deleteNextOwner->name),
                                        'leave' => '<a href="#sharing" @click="showConfirmDelete = false" class="font-semibold text-blue-700 underline">'.e(__('piggy_bank_delete_handover_leave')).'</a>',
                                    ]) !!}
                                </p>
                            @endif
                        </div>
                    @endif

                    <div>
                        <label for="piggy-bank-delete-name" class="block font-medium text-sm text-gray-600">
                            {{ __('piggy_bank_delete_name_label') }}
                            <span class="font-semibold text-gray-900">{{ $piggyBank->name }}</span>
                        </label>
                        <x-text-input
                            id="piggy-bank-delete-name"
                            name="confirm_name"
                            type="text"
                            form="piggy-bank-delete-form"
                            x-model="typedName"
                            x-ref="confirmName"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            class="mt-1 block w-full text-base"
                        />
                        <x-input-error :messages="$errors->get('confirm_name')" class="mt-2" />
                    </div>
                </div>
            </x-slot>

            <x-slot:actions>
                <div class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                    <form id="piggy-bank-delete-form"
                          action="{{ localizedRoute('localized.piggy-banks.destroy', ['piggy_id' => $piggyBank->id]) }}"
                          method="POST">
                        @csrf
                        @method('DELETE')
                        <x-danger-button
                            type="submit"
                            x-bind:disabled="! nameMatches"
                            class="w-[200px] sm:w-auto justify-center sm:justify-start disabled:opacity-25 disabled:cursor-not-allowed"
                        >
                            {{ __('piggy_bank_delete_confirm') }}
                        </x-danger-button>
                    </form>

                    <x-secondary-button
                        @click="showConfirmDelete = false"
                        class="w-[200px] sm:w-auto justify-center sm:justify-start"
                    >
                        {{ __('Cancel') }}
                    </x-secondary-button>
                </div>
            </x-slot:actions>
        </x-confirmation-dialog>
    </div>
@endcan
