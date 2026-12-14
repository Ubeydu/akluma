{{--
    A calendar icon inside the right end of a date input, on touch screens only (#925).
    Chrome on Android draws an empty date input as a blank box, with no icon and no date
    format, while desktop browsers draw their own icon, so this one never shows there.
    Place it after the input in a `relative` wrapper and give the input `pointer-coarse:pr-10`
    and `pointer-coarse:[&::-webkit-calendar-picker-indicator]:opacity-0`. A touch device that
    draws the desktop field (or Chrome's device mode) would otherwise show two icons; the
    native one stays tappable under this one, which lets taps through to it.
--}}
<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"
     class="pointer-events-none absolute right-3 top-1/2 hidden size-5 -translate-y-1/2 text-gray-400 pointer-coarse:block"
     aria-hidden="true" data-date-input-icon>
    <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 0 1 2.25-2.25h13.5A2.25 2.25 0 0 1 21 7.5v11.25m-18 0A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75m-18 0v-7.5A2.25 2.25 0 0 1 5.25 9h13.5A2.25 2.25 0 0 1 21 11.25v7.5" />
</svg>
