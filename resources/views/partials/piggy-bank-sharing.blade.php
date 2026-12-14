{{--
    The sharing card on a classic piggy bank page (#576), in its compact form: who is in,
    one Invite button and a short footer, with everything else one tap away (the Premium
    note on the pill, Remove in each person's menu, the rules behind "Who can do what",
    unused links folded). $sharing comes from SharedPiggyBankService::sharingCard(). These
    controls only mirror the server's checks, which are the real guard.
--}}
@php
    $viewerTimezone = auth()->user()->timezone ?: 'UTC';
    $formatDate = fn ($date) => $date->timezone($viewerTimezone)->translatedFormat('d M Y');
    $formatShortDate = fn ($date) => $date->timezone($viewerTimezone)->translatedFormat('d M');
    $initials = fn (string $name) => mb_strtoupper(collect(preg_split('/\s+/u', trim($name)))->filter()->take(2)->map(fn ($word) => mb_substr($word, 0, 1))->implode('')) ?: '?';
    $avatarColors = ['bg-indigo-100 text-indigo-800', 'bg-pink-100 text-pink-800', 'bg-amber-100 text-amber-800', 'bg-emerald-100 text-emerald-800', 'bg-sky-100 text-sky-800', 'bg-gray-200 text-gray-700'];
    $peopleCount = 1 + $sharing['members']->count();
    $linkClass = 'font-semibold text-blue-700 underline';
    $invitePanelOpen = $errors->has('label');
@endphp

<section id="sharing" class="mt-6 rounded-lg border border-gray-200 p-4 sm:p-6"
         x-data="{ showTip: false, menuFor: null, showRules: false, showChanges: false, showInvite: @js($invitePanelOpen), showPending: false, showRemove: false, removeName: '', removeAction: '', showLeave: false }">

    {{-- Title, the tier badge with its note (#951), and the count --}}
    <div class="relative flex items-start justify-between gap-2">
        <div class="flex min-w-0 flex-col gap-0.5 lg:flex-row lg:items-center lg:gap-3">
            <h2 class="text-base font-semibold text-gray-900">{{ __('share_card_title') }}</h2>
            @if($piggyBank->isShared())
                <p class="flex flex-wrap items-center gap-x-1.5 whitespace-nowrap text-[13px] text-gray-500">
                    <span>{{ __($peopleCount === 1 ? 'share_people_count_one' : 'share_people_count_many', ['count' => $peopleCount]) }}</span>
                    <span class="size-[3px] rounded-full bg-gray-400" aria-hidden="true"></span>
                    <span>{{ __('share_since', ['date' => $formatDate($piggyBank->shared_at)]) }}</span>
                </p>
            @endif
        </div>
        {{-- A viewer with Premium reads "In your Premium" instead of the badge and its note (#1031). --}}
        @if(\App\Helpers\PremiumHelper::includes(auth()->user()))
            <x-premium.included :feature="\App\Enums\Feature::SharedPiggyBankInvites" as="chip" class="shrink-0" />
        @elseif(\App\Enums\Feature::SharedPiggyBankInvites->isPremium())
            <x-feature-badge :feature="\App\Enums\Feature::SharedPiggyBankInvites" as="button" type="button"
                             x-on:click="showTip = ! showTip" x-on:click.outside="showTip = false"
                             class="inline-flex shrink-0 items-center gap-1 pr-1.5 pl-2 cursor-pointer"
                             x-bind:aria-expanded="showTip">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-3.5 opacity-85" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z" />
                </svg>
            </x-feature-badge>
            <div x-show="showTip" x-cloak role="tooltip"
                 class="absolute right-0 top-8 z-20 w-60 rounded-lg bg-gray-900 px-3 py-2.5 text-[13px] leading-snug text-white shadow-lg">
                {{ \App\Enums\Feature::SharedPiggyBankInvites->note() }}
            </div>
        @endif
    </div>

    @if($sharing['handover'])
        <p class="mt-2 text-sm text-gray-600" data-sharing-handover>
            {{ $sharing['handover']['newOwnerIsViewer'] && $sharing['isOwner']
                ? __('share_handover_line_you', ['old_owner' => $sharing['handover']['previousOwnerName'], 'date' => $formatShortDate($sharing['handover']['at'])])
                : __('share_handover_line', ['new_owner' => $sharing['handover']['newOwnerName'], 'old_owner' => $sharing['handover']['previousOwnerName'], 'date' => $formatShortDate($sharing['handover']['at'])]) }}
        </p>
    @endif

    @if($sharing['reminderOffNote'])
        <p class="mt-2 text-sm text-amber-800" data-sharing-reminder-off>{{ __('share_reminder_off_short') }}</p>
    @endif

    @if(! $piggyBank->isShared())
        <p class="mt-1 text-sm text-gray-600">{{ __('share_unshared_intro', ['max' => \App\Models\PiggyBank::MAX_MEMBERS]) }}</p>
    @endif

    {{-- Shown once, right after a link is made --}}
    @if($sharing['isOwner'] && $sharing['newInvite'])
        @php $newInvite = $sharing['newInvite']; @endphp
        <div class="mt-3 max-w-md rounded-[10px] border border-emerald-200 bg-emerald-50 p-3" data-sharing-new-invite x-data="{ copied: false }">
            <p class="text-sm font-semibold text-emerald-800">
                {{ $newInvite['invite']->label
                    ? __('share_ready_title_for', ['label' => $newInvite['invite']->label])
                    : __('share_ready_title') }}
            </p>
            <div class="mt-2 flex items-center gap-2">
                <label for="new-invite-link" class="sr-only">{{ __('share_link_unlabelled') }}</label>
                <input id="new-invite-link" type="text" readonly value="{{ $newInvite['url'] }}"
                       class="min-w-0 flex-1 rounded-md border-gray-300 bg-white py-2 px-3 font-mono text-sm text-gray-900"
                       @focus="$el.select()">
                <button type="button"
                        @click="navigator.clipboard.writeText(@js($newInvite['url'])).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                        class="inline-flex h-[38px] shrink-0 items-center rounded-lg bg-indigo-600 px-3.5 text-sm font-semibold text-white hover:bg-indigo-700 cursor-pointer">
                    <span x-show="! copied">{{ __('share_copy') }}</span>
                    <span x-show="copied" x-cloak>{{ __('share_copied') }}</span>
                </button>
            </div>
            <p class="mt-2 text-xs text-emerald-800">{{ __('share_ready_send', ['date' => $formatShortDate($newInvite['invite']->expires_at)]) }}</p>
        </div>
    @endif

    <div class="mt-3 flex flex-col gap-3">
        {{-- People --}}
        @if($piggyBank->isShared())
            <ul class="min-w-0 flex-1 divide-y divide-gray-100">
                @foreach([$sharing['owner'], ...$sharing['members']] as $index => $person)
                    @php $isOwnerRow = $index === 0; @endphp
                    <li class="flex items-center gap-2.5 py-2" @unless($isOwnerRow) data-sharing-member="{{ $person->id }}" @endunless>
                        <span class="flex size-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $avatarColors[$index % count($avatarColors)] }}" aria-hidden="true">{{ $initials($person->name) }}</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-gray-900 break-words">
                                {{ $person->id === auth()->id() ? __('share_person_you', ['name' => $person->name]) : $person->name }}
                            </p>
                            @unless($isOwnerRow)
                                <p class="text-xs text-gray-500">{{ __('share_joined_short', ['date' => $formatShortDate($person->pivot->joined_at)]) }}</p>
                            @endunless
                        </div>
                        @if($isOwnerRow)
                            <span class="shrink-0 rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-indigo-700">{{ __('share_role_owner') }}</span>
                        @elseif($sharing['isOwner'])
                            <div class="relative shrink-0" @click.outside="if (menuFor === {{ $person->id }}) menuFor = null">
                                <button type="button" @click="menuFor = menuFor === {{ $person->id }} ? null : {{ $person->id }}"
                                        :class="menuFor === {{ $person->id }} ? 'bg-gray-100 text-gray-900' : 'text-gray-500'"
                                        class="flex size-9 items-center justify-center rounded-lg hover:bg-gray-100 cursor-pointer"
                                        aria-label="{{ __('share_options_for', ['name' => $person->name]) }}" :aria-expanded="menuFor === {{ $person->id }}">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-5" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 12a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Zm6 0a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Zm6 0a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Z" />
                                    </svg>
                                </button>
                                <div x-show="menuFor === {{ $person->id }}" x-cloak role="menu"
                                     class="absolute right-0 top-10 z-20 w-56 rounded-[10px] border border-gray-200 bg-white p-1 shadow-lg">
                                    <button type="button" role="menuitem"
                                            @click="menuFor = null; removeName = @js($person->name); removeAction = @js(localizedRoute('localized.piggy-banks.members.destroy', ['piggy_id' => $piggyBank->id, 'user_id' => $person->id])); showRemove = true"
                                            class="flex min-h-11 w-full items-center gap-2 rounded-md px-3 text-left text-sm text-red-700 hover:bg-red-50 cursor-pointer">
                                        {{ __('share_remove_menu') }}
                                    </button>
                                </div>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        {{-- Unused links and inviting, the owner's only --}}
        @if($sharing['isOwner'])
            <div class="flex flex-col gap-2">
                @if($sharing['pendingInvites']->isNotEmpty())
                    <div>
                        <button type="button" @click="showPending = ! showPending" :aria-expanded="showPending"
                                class="flex min-h-9 items-center gap-1.5 text-[13px] font-medium text-gray-600 cursor-pointer">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-3.5 transition-transform" :class="showPending ? 'rotate-90' : ''" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" />
                            </svg>
                            {{ __($sharing['pendingInvites']->count() === 1 ? 'share_pending_count_one' : 'share_pending_count_many', ['count' => $sharing['pendingInvites']->count()]) }}
                        </button>
                        <ul x-show="showPending" x-cloak class="max-w-md divide-y divide-gray-100 pl-5">
                            @foreach($sharing['pendingInvites'] as $pending)
                                <li class="flex items-center gap-2 py-2" data-sharing-invite="{{ $pending['invite']->id }}" x-data="{ copied: false }">
                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm font-medium text-gray-900 break-words">
                                            {{ $pending['invite']->label ? __('share_link_for', ['label' => $pending['invite']->label]) : __('share_link_unlabelled') }}
                                        </p>
                                        <p class="text-xs text-gray-500">
                                            <span x-show="! copied">{{ __('share_link_until', ['date' => $formatShortDate($pending['invite']->expires_at)]) }}</span>
                                            <span x-show="copied" x-cloak class="text-emerald-700">{{ __('share_copied') }}</span>
                                        </p>
                                    </div>
                                    <button type="button" aria-label="{{ __('share_copy_link_aria') }}"
                                            @click="navigator.clipboard.writeText(@js($pending['url'])).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                                            class="flex size-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 cursor-pointer">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-4" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 0 1-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 0 1 1.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 0 0-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 0 1-1.125-1.125v-9.25m12 6.625v-1.875a3.375 3.375 0 0 0-3.375-3.375h-1.5a1.125 1.125 0 0 1-1.125-1.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25" />
                                        </svg>
                                    </button>
                                    <form method="POST" action="{{ localizedRoute('localized.piggy-banks.invites.destroy', ['piggy_id' => $piggyBank->id, 'invite_id' => $pending['invite']->id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" aria-label="{{ __('share_cancel_link_aria') }}"
                                                class="flex size-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 cursor-pointer">
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-4" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                            </svg>
                                        </button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if($piggyBank->vault_id && ! $piggyBank->isShared())
                    <p class="text-sm text-gray-600" data-sharing-vault-blocks>{{ __('share_vault_blocks') }}</p>
                @elseif($sharing['canInvite'] && ! auth()->user()->canUse(\App\Enums\Feature::SharedPiggyBankInvites))
                    {{-- Inviting is premium once the paid plan launches (#951); links already made still work --}}
                    <p class="flex items-center gap-1.5 text-sm text-gray-600" data-sharing-invite-locked>
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-4 shrink-0 text-indigo-600" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z" />
                        </svg>
                        {{ __('share_invite_premium') }}
                    </p>
                    {{-- The way to Premium under the lock line (#1031) --}}
                    <x-premium.offer class="mt-1 sm:self-start sm:px-6" />
                @elseif($sharing['canInvite'])
                    <div x-show="! showInvite" class="flex flex-wrap items-center gap-3">
                        <button type="button" @click="showInvite = true; $nextTick(() => $refs.inviteLabel.focus())"
                                class="inline-flex h-10 items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 text-sm font-semibold text-white hover:bg-indigo-700 cursor-pointer">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-4" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                            {{ __('share_invite_someone') }}
                        </button>
                        @if($piggyBank->isShared())
                            <span class="text-[13px] text-gray-500">
                                {{ __($sharing['placesLeft'] === 1 ? 'share_places_left_one' : 'share_places_left_many', ['count' => $sharing['placesLeft']]) }}
                            </span>
                        @endif
                    </div>
                    <form x-show="showInvite" x-cloak method="POST"
                          action="{{ localizedRoute('localized.piggy-banks.invites.store', ['piggy_id' => $piggyBank->id]) }}"
                          class="max-w-md rounded-[10px] border border-gray-200 bg-gray-50 p-3">
                        @csrf
                        <label for="invite-label" class="block text-sm font-medium text-gray-700">
                            {{ __('share_label_label') }} <span class="font-normal text-gray-400">{{ __('share_label_optional') }}</span>
                        </label>
                        <input id="invite-label" name="label" type="text" maxlength="50" value="{{ old('label') }}" x-ref="inviteLabel"
                               placeholder="{{ __('share_label_placeholder') }}"
                               class="mt-1 block w-full rounded-md border-gray-300 shadow-xs">
                        <x-input-error :messages="$errors->get('label')" class="mt-1" />
                        <div class="mt-3 flex items-center gap-2">
                            <button type="submit" class="inline-flex h-10 items-center rounded-lg bg-indigo-600 px-3.5 text-sm font-semibold text-white hover:bg-indigo-700 cursor-pointer">
                                {{ __('share_create_link') }}
                            </button>
                            <button type="button" @click="showInvite = false" class="inline-flex h-10 items-center rounded-lg px-3 text-sm font-medium text-gray-600 hover:bg-gray-100 cursor-pointer">
                                {{ __('Cancel') }}
                            </button>
                        </div>
                        <p class="mt-2 text-xs text-gray-500">{{ __('share_link_rule') }}</p>
                    </form>
                @elseif($piggyBank->status === 'active' && $sharing['placesLeft'] === 0)
                    <p class="text-sm text-gray-600">{{ __('share_no_places') }}</p>
                @endif
            </div>
        @endif
    </div>

    {{-- Footer: the rules, or what changes before anyone joins, and Leave --}}
    <div class="mt-3 border-t border-gray-200 pt-1">
        <div class="flex items-center justify-between gap-2">
            @if($piggyBank->isShared())
                <button type="button" @click="showRules = ! showRules" :aria-expanded="showRules"
                        class="flex min-h-9 items-center gap-1.5 text-[13px] font-medium text-gray-600 cursor-pointer">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-3.5 transition-transform" :class="showRules ? 'rotate-90' : ''" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" />
                    </svg>
                    {{ __('share_who_can') }}
                </button>
            @else
                <button type="button" @click="showChanges = ! showChanges" :aria-expanded="showChanges"
                        class="flex min-h-9 items-center gap-1.5 text-[13px] font-medium text-gray-600 cursor-pointer" data-sharing-before-join>
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-3.5 transition-transform" :class="showChanges ? 'rotate-90' : ''" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" />
                    </svg>
                    {{ __('share_what_changes') }}
                </button>
            @endif

            @if(! $sharing['isOwner'] || $sharing['members']->isNotEmpty())
                <button type="button" @click="showLeave = true" class="min-h-10 text-[13px] text-gray-500 underline hover:text-gray-700 cursor-pointer">
                    {{ __('share_leave_link') }}
                </button>
            @endif
        </div>

        @if($piggyBank->isShared())
            <dl x-show="showRules" x-cloak class="flex flex-col gap-2 pb-1 pl-5 text-sm">
                <div>
                    <dt class="font-semibold text-gray-900">{{ __('share_rules_everyone_label') }}</dt>
                    <dd class="text-gray-600">{{ __('share_rules_everyone') }}</dd>
                </div>
                <div>
                    <dt class="font-semibold text-gray-900">
                        {{ $sharing['isOwner'] ? __('share_rules_owner_you') : __('share_rules_owner_named', ['owner' => $sharing['owner']->name]) }}
                    </dt>
                    <dd class="text-gray-600">{{ __('share_rules_owner') }}</dd>
                </div>
            </dl>
        @else
            <ul x-show="showChanges" x-cloak class="flex list-disc flex-col gap-2 pb-1 pl-9 text-sm text-gray-600">
                <li>{!! __('share_changes_dashboard', [
                    'dashboard' => '<a href="'.e(localizedRoute('localized.dashboard')).'" class="'.$linkClass.'">'.e(__('Dashboard')).'</a>',
                    'money_card' => e(__('dashboard_money_heading')),
                    'goals_card' => e(__('dashboard_goals_title')),
                ]) !!}</li>
                <li>{!! __('share_changes_statistics', [
                    'statistics' => '<a href="'.e(localizedRoute('localized.statistics')).'" class="'.$linkClass.'">'.e(__('Statistics')).'</a>',
                    'load_card' => e(__('saving_load.heading')),
                ]) !!}</li>
                <li>{{ __('share_changes_rules') }}</li>
            </ul>
        @endif
    </div>

    {{-- Remove a member --}}
    @if($sharing['isOwner'])
        <x-confirmation-dialog show="showRemove">
            <x-slot:title>
                <span class="text-lg font-medium text-gray-900" x-text="@js(__('share_remove_title', ['member' => '__MEMBER__', 'name' => $piggyBank->name])).replace('__MEMBER__', removeName)"></span>
            </x-slot>
            <x-slot:content>
                <p class="text-sm text-gray-600" x-text="@js(__('share_remove_text', ['member' => '__MEMBER__'])).replaceAll('__MEMBER__', removeName)"></p>
            </x-slot>
            <x-slot:actions>
                <form method="POST" :action="removeAction" class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                    @csrf
                    @method('DELETE')
                    <x-danger-button class="w-[200px] sm:w-auto justify-center">{{ __('share_remove_confirm') }}</x-danger-button>
                    <x-secondary-button type="button" @click="showRemove = false" class="w-[200px] sm:w-auto justify-center">{{ __('No, cancel') }}</x-secondary-button>
                </form>
            </x-slot:actions>
        </x-confirmation-dialog>
    @endif

    {{-- Leave --}}
    <x-confirmation-dialog show="showLeave">
        <x-slot:title>
            <span class="text-lg font-medium text-gray-900">{{ __('share_leave_title', ['name' => $piggyBank->name]) }}</span>
        </x-slot>
        <x-slot:content>
            <p class="text-sm text-gray-600">
                {{ $sharing['isOwner'] && $sharing['nextOwner']
                    ? __('share_leave_text_owner', ['new_owner' => $sharing['nextOwner']->name])
                    : __('share_leave_text_member') }}
            </p>
        </x-slot>
        <x-slot:actions>
            <form method="POST" action="{{ localizedRoute('localized.piggy-banks.leave', ['piggy_id' => $piggyBank->id]) }}" class="flex flex-col sm:flex-row items-center sm:items-stretch space-y-4 sm:space-y-0 sm:gap-3 sm:justify-end">
                @csrf
                <x-danger-button class="w-[200px] sm:w-auto justify-center">{{ __('share_leave_confirm') }}</x-danger-button>
                <x-secondary-button type="button" @click="showLeave = false" class="w-[200px] sm:w-auto justify-center">{{ __('No, cancel') }}</x-secondary-button>
            </form>
        </x-slot:actions>
    </x-confirmation-dialog>
</section>
