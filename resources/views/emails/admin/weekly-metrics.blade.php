@php
    $share = fn (int $count, int $of) => $of > 0 ? ' ('.round($count / $of * 100).'%)' : '';
    $week = fn (array $period) => $period['start']->format('M j').' – '.$period['end']->copy()->subDay()->format('M j');
    $arrive = $overview['arrive'];
    $start = $overview['start'];
    $keep = $overview['keep'];
    $finish = $overview['finish'];
    $retention = $overview['retention']->first();
@endphp
@component('mail::message')
# Akluma weekly

Organic users only: admins and excluded accounts are left out. Visitors are in Plausible's own email.

## Arrive
- **{{ $arrive['current']['total'] }}** {{ Str::plural('signup', $arrive['current']['total']) }} ({{ $week($arrive['current']) }}), against {{ $arrive['previous']['total'] }} the week before
- Google {{ $arrive['current']['by_method']['google'] }} · Password {{ $arrive['current']['by_method']['password'] }} · Email code {{ $arrive['current']['by_method']['email_code'] }} · Unknown {{ $arrive['current']['by_method']['unknown'] }}

## Start
Signed up {{ $week($start['current']) }}, judged on their first 7 days:
- **{{ $start['current']['created'] }} of {{ $start['current']['signups'] }}** created a piggy bank{{ $share($start['current']['created'], $start['current']['signups']) }}, against {{ $start['previous']['created'] }} of {{ $start['previous']['signups'] }} the week before
- **{{ $start['current']['started'] }} of {{ $start['current']['signups'] }}** put money in{{ $share($start['current']['started'], $start['current']['signups']) }}, against {{ $start['previous']['started'] }} of {{ $start['previous']['signups'] }} the week before

## Keep
As of {{ $keep['current']['measured_at']->format('M j') }}, against {{ $keep['previous']['measured_at']->format('M j') }}:
- **{{ $keep['current']['on_track'] }} of {{ $keep['current']['on_track'] + $keep['current']['behind'] }}** scheduled piggy banks on track{{ $share($keep['current']['on_track'], $keep['current']['on_track'] + $keep['current']['behind']) }}, against {{ $keep['previous']['on_track'] }} of {{ $keep['previous']['on_track'] + $keep['previous']['behind'] }}
- **{{ $keep['current']['kept_up'] }} of {{ $keep['current']['classic'] }}** classic piggy banks got money in 90 days{{ $share($keep['current']['kept_up'], $keep['current']['classic']) }}, against {{ $keep['previous']['kept_up'] }} of {{ $keep['previous']['classic'] }}
@if($retention)
- Signed up in {{ $retention['month']->format('F Y') }}: {{ $retention['retained'] }} of {{ $retention['signups'] }} came back in {{ $retention['month']->copy()->addMonth()->format('F') }}{{ $share($retention['retained'], $retention['signups']) }}@unless($retention['complete']) so far @endunless
@endif

## Finish
Piggy banks that ended in the last 30 days:
- **{{ $finish['current']['reached'] }} of {{ $finish['current']['ended'] }}** reached their goal{{ $share($finish['current']['reached'], $finish['current']['ended']) }}, against {{ $finish['previous']['reached'] }} of {{ $finish['previous']['ended'] }} the 30 days before
- {{ $finish['current']['done_short'] }} marked done short · {{ $finish['current']['cancelled'] }} cancelled

@component('mail::button', ['url' => route('admin.stats')])
Open the overview
@endcomponent

Akluma System
@endcomponent
