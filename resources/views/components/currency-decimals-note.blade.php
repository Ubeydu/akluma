{{--
    The line telling a saver that Akluma takes fewer decimals than the currency officially has
    (#643, Decision 11), from CurrencyHelper::decimalsNote(). Rendered hidden when nothing is
    cut, so a form whose currency changes in the browser can fill and show it from the chosen
    option's data-decimals-note.
--}}
@props(['currency'])

@php($note = \App\Helpers\CurrencyHelper::decimalsNote($currency))

<p data-decimals-note {{ $attributes->merge(['class' => 'mt-1 text-xs text-gray-500'.($note ? '' : ' hidden')]) }}>{{ $note }}</p>
