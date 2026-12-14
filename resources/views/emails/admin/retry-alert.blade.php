@component('mail::message')
# Admin Retry Alert

@if($saving instanceof \App\Models\ClassicReminderSend)
Classic reminder ID **{{ $saving->id }}** has failed to send an email **{{ $attemptCount }} times**.

- Piggy Bank: **{{ $saving->piggyBank->name }}**
- User: **{{ $saving->piggyBank->user->email }}**
- Due On: **{{ $saving->due_on->toDateString() }}**
@else
Saving ID **{{ $saving->id }}** has failed to send an email **{{ $attemptCount }} times**.

- Piggy Bank: **{{ $saving->piggyBank->name }}**
- User: **{{ $saving->piggyBank->user->email }}**
- Saving Date: **{{ $saving->saving_date->toDateString() }}**
@endif

You may want to investigate this saving.

Thanks,<br>
Akluma System
@endcomponent
