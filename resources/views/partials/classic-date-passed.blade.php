{{--
    The one line a classic piggy bank's page shows once its date to aim for has passed (#1104),
    above the money card and in place of the date line under the name. The including page
    decides when: the date is before the viewer's today and the piggy bank is active.

    It is the same line for the owner, a member and a solo saver, in neutral colours, and it
    carries no amount, because the money card below shows what is saved. Nothing happened by
    itself on the date, so everything here only points at controls that already exist:

    - "Change or remove the date", for the owner and members, dispatches classic-date-edit on
      the window. The settings card listens, opens in edit and focuses the date field.
    - "Mark as done", for the owner only, is a plain link to the status select further down.
      It scrolls there and does nothing else; the select and its confirmation do the rest.
    - The reminder sentence, for the owner only, shows while the savings reminder is on. A
      deposit that reaches the target switches the reminder off without a reload and
      dispatches classic-reminder-switched-off, which hides the sentence to match.

    $piggyBank: the classic piggy bank
    $isOwner: whether the viewer owns it
--}}
<section x-data="{ reminderOn: {{ $piggyBank->classic_reminder_enabled ? 'true' : 'false' }} }"
         @classic-reminder-switched-off.window="reminderOn = false"
         id="classic-date-passed"
         aria-labelledby="classic-date-passed-line"
         class="mb-4 flex flex-col gap-3.5 rounded-xl border border-slate-200 bg-slate-50 p-4.5">
    <p id="classic-date-passed-line" class="text-base font-semibold text-gray-900">
        {{ __('classic_target_date_passed', ['date' => $piggyBank->classic_target_date->translatedFormat('j F Y')]) }}
    </p>

    <div class="flex flex-col gap-1.5">
        <button type="button"
                @click="$dispatch('classic-date-edit')"
                class="h-11 w-full rounded-md border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-900 hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 cursor-pointer">
            {{ __('classic_target_date_passed_change') }}
        </button>

        @if($isOwner)
            <a href="#piggy-bank-status-{{ $piggyBank->id }}"
               class="flex h-11 items-center justify-center text-sm font-semibold text-indigo-600 hover:text-indigo-800">
                {{ __('classic_target_date_passed_mark_done') }}
            </a>
        @endif
    </div>

    @if($isOwner && $piggyBank->classic_reminder_enabled)
        <p x-show="reminderOn" class="border-t border-slate-200 pt-3.5 text-sm leading-5 text-gray-700" data-date-passed-reminder>
            {{ __('classic_target_date_passed_reminder') }}
        </p>
    @endif
</section>
