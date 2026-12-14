{{--
    What the Dashboard or Statistics counts of shared piggy banks (#576), shown only to a user
    who owns, belongs to or has moved money in one. $noteKey is 'dashboard' or 'statistics'.
    Each note names the cards it means and links to the other page, so a newcomer can find them.
--}}
@php
    $noteLinkClass = 'font-semibold underline';
    $noteLink = fn (string $route, string $label) => '<a href="'.e(localizedRoute($route)).'" class="'.$noteLinkClass.'">'.e($label).'</a>';
    $noteCards = [
        'money_card' => e(__('dashboard_money_heading')),
        'goals_card' => e(__('dashboard_goals_title')),
        'attention' => e(__('dashboard_attention_heading')),
        'load_card' => e(__('saving_load.heading')),
        'dashboard' => $noteLink('localized.dashboard', __('Dashboard')),
        'statistics' => $noteLink('localized.statistics', __('Statistics')),
    ];
@endphp
<div class="flex gap-2.5 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800" data-shared-note="{{ $noteKey }}">
    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-5 shrink-0" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
    </svg>
    <div class="flex flex-col gap-1.5">
        <p>{!! __('shared_note_'.$noteKey.'_first', $noteCards) !!}</p>
        <p>{!! __('shared_note_'.$noteKey.'_second', $noteCards) !!}</p>
    </div>
</div>
