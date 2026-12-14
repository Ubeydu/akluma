{{--
    The info icon that opens a tooltip beside a label or a heading (#1116). Every view uses
    this component, so the tap area is defined once.

    The 16px icon sits in a button with 14px of padding and the same negative margin: the
    tap area is 44px while the layout box stays 16px, so the row and the bubble sit where
    they would with a bare icon. The outer span carries `@mouseenter` and `@mouseleave`, and
    nothing else opens or closes the bubble. They sit on the span, which holds the button and
    the bubble, because the open bubble covers the bottom of the tap area: on the button
    alone, a pointer resting there would open and close the bubble without end. A `@click`
    toggle beside them makes a phone need two taps, because a tap fires `mouseenter` and
    then `click`, which opens the bubble and closes it at once.

    Classes on the tag go to the outer span. Each call site passes the width, padding and
    position of its bubble, because those differ with where the icon sits on the page.

    $text: the tooltip text; leave it out and use the slot when the text needs Blade logic
    $iconClass: the icon's colour and hover colour
    $bubbleClass: the bubble's width, horizontal padding and position
    $bubbleStyle: an inline style for the bubble
    $edgeAware: position the bubble by how close it is to the viewport's edges
    $fixed: place the bubble against the viewport instead of the icon's span, for an icon
        inside a scroll box, which would cut an absolutely positioned bubble. The bubble opens
        under the icon with its right edge on the icon's, kept 8px inside the viewport. It
        does not follow the page when the page scrolls while it is open.
    $label: an aria-label for the button; without one the button is named "More information"
--}}
@props([
    'text' => null,
    'iconClass' => 'text-gray-500 hover:text-gray-800',
    'bubbleClass' => '',
    'bubbleStyle' => null,
    'edgeAware' => false,
    'fixed' => false,
    'label' => null,
])

<span x-data="{ showTooltip: false }" {{ $attributes->class('relative cursor-help') }}
      @mouseenter="showTooltip = true"
      @mouseleave="showTooltip = false">
    <button type="button" class="block p-3.5 -m-3.5 cursor-help"
            aria-label="{{ $label ?? __('info_tooltip_label') }}">
        <svg xmlns="http://www.w3.org/2000/svg"
             fill="none"
             viewBox="0 0 24 24"
             stroke-width="2"
             stroke="currentColor"
             class="w-4 h-4 {{ $iconClass }} transition-colors duration-200">
            <path stroke-linecap="round"
                  stroke-linejoin="round"
                  d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z" />
        </svg>
    </button>
    <div x-show="showTooltip"
         x-cloak
         class="{{ $fixed ? 'fixed' : 'absolute mt-2' }} z-10 py-2 text-sm bg-gray-900 text-white rounded-lg shadow-lg {{ $bubbleClass }}"
         @if($fixed)
             x-effect="if (showTooltip) { $nextTick(() => {
                const icon = $root.getBoundingClientRect();
                const width = $el.offsetWidth;
                $el.style.top = (icon.bottom + 8) + 'px';
                $el.style.left = Math.max(8, Math.min(icon.right - width, window.innerWidth - width - 8)) + 'px';
             }) }"
         @endif
         @if($edgeAware)
             :class="{
                'left-0 ml-2': $el.getBoundingClientRect().left < 150,
                'right-0 mr-2': $el.getBoundingClientRect().right > window.innerWidth - 150,
                'left-1/2 -translate-x-1/2': $el.getBoundingClientRect().left >= 150 && $el.getBoundingClientRect().right <= window.innerWidth - 150
             }"
         @endif
         @if($bubbleStyle) style="{{ $bubbleStyle }}" @endif
         role="tooltip">
        {{ $text ?? $slot }}
    </div>
</span>
