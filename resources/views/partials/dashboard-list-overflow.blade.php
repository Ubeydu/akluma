{{--
    Shown whenever a dashboard list withheld rows. Every list on this page is capped for
    readability, so every one of them has to be able to say what it left out: a card that
    silently truncates reads as "this is all of it".

    The link goes to the piggy banks index because every list on this page is now one row
    per piggy bank, so the hidden items are piggy banks and that is the page listing them.

    Singular and plural as two separate strings, matching dashboard-saving-goals.blade.php.
    $more is only bounded below by 1, so a list holding exactly one row back rendered
    "and 1 more piggy banks". Turkish takes the same form after any numeral, so both its
    keys read the same; keeping two keys anyway means the view never has to know that.

    Expects: $more (int).
--}}
@if($more > 0)
    <p class="text-sm mt-3">
        <a href="{{ localizedRoute('localized.piggy-banks.index') }}"
           class="text-indigo-600 hover:text-indigo-800">
            @if($more === 1)
                {{ __('dashboard_list_overflow_one', ['count' => $more]) }}
            @else
                {{ __('dashboard_list_overflow_many', ['count' => $more]) }}
            @endif
        </a>
    </p>
@endif
