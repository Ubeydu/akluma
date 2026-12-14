{{--
    What Match my bank found (#1024), shown at the top of the receiving piggy bank's own money
    dialog: the bank account's figure, what the vault (or the piggy bank) held in Akluma, and the
    difference with its direction. Names wrap and are never cut. It
    sits inside the dialog, in its title, so it scrolls with a long "What is this money for?"
    list and never covers it. Spans only, because the dialog's title is a heading.

    $handoff    from PiggyBankController::accountCheckHandoff()
    $piggyBank  the receiving piggy bank
    $show       the Alpine expression that is true while the amount is still the checked one
--}}
@php $takeOut = $handoff['type'] === 'manual_withdraw'; @endphp

<span x-show="{{ $show }}"
      role="status"
      data-account-check-result
      class="mb-4 flex flex-col gap-2 rounded-xl bg-gray-50 px-3 py-3 text-left">
    <span class="flex items-start gap-3">
        <span class="flex size-[34px] shrink-0 items-center justify-center rounded-[10px] bg-blue-100">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="size-[19px] text-blue-700" aria-hidden="true">
                <path d="M3 10l9-6 9 6" /><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8" /><path d="M3 21h18" />
            </svg>
        </span>
        <span class="min-w-0 grow break-words pt-1.5 text-[15px] text-gray-700">{{ __('account_check.your_account') }}</span>
        <span class="shrink-0 pt-1 text-[17px] font-semibold text-gray-900">{{ $handoff['account'] }}</span>
    </span>

    <span class="flex items-start gap-3">
        <span class="flex size-[34px] shrink-0 items-center justify-center rounded-[10px] bg-green-100">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="size-[19px] text-green-700" aria-hidden="true">
                <path d="M19 5c-1.5 0-2.8 1.4-3 2-3.5-1.5-11-.3-11 5 0 1.8 0 3 2 4.5V20h4v-2h3v2h4v-4c1-.5 1.7-1 2-2h2v-4h-2c0-1-.5-1.5-1-2V5z" /><circle cx="16" cy="11" r="0.6" />
            </svg>
        </span>
        <span class="min-w-0 grow break-words pt-1.5 text-[15px] text-gray-700">{{ $handoff['held_label'] }}</span>
        <span class="shrink-0 pt-1 text-[17px] font-semibold text-gray-900">{{ $handoff['held'] }}</span>
    </span>

    <span class="my-0.5 block h-px bg-gray-200"></span>

    <span class="flex items-start gap-3">
        <span class="flex size-[34px] shrink-0 items-center justify-center rounded-full {{ $takeOut ? 'bg-orange-700' : 'bg-green-500' }}">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" class="size-[18px] text-white" aria-hidden="true">
                @if($takeOut)
                    <path d="M5 12h14" />
                @else
                    <path d="M12 5v14M5 12h14" />
                @endif
            </svg>
        </span>
        <span class="flex min-w-0 grow items-start gap-1.5 pt-1.5 text-[15px] text-gray-700">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="mt-[3px] size-4 shrink-0 text-gray-500" aria-hidden="true">
                @if($takeOut)
                    <path d="M19 12H5M11 6l-6 6 6 6" />
                @else
                    <path d="M5 12h14M13 6l6 6-6 6" />
                @endif
            </svg>
            <span class="min-w-0 break-words">{{ $takeOut ? __('account_check.out_of', ['name' => $piggyBank->name]) : $piggyBank->name }}</span>
        </span>
        <span class="shrink-0 text-[22px] font-bold leading-[34px] {{ $takeOut ? 'text-orange-700' : 'text-green-700' }}">{{ $handoff['difference'] }}</span>
    </span>
</span>
