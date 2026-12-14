<x-mail::message>
# Two Premium subscriptions

User **{{ $userId }}** has just paid for a new Premium subscription while an earlier one is still running, so they are paying twice.

- New subscription: **{{ $subscriptionId }}** (payment {{ $transactionId }})
- Earlier subscription: **{{ $otherSubscriptionId }}**

In the Paddle dashboard, cancel the new subscription and refund its payment. The refund removes its Premium grant in Akluma; the earlier subscription keeps the user's Premium.

<x-mail::button :url="route('admin.users.show', $userId)">
Open the user in Akluma
</x-mail::button>

Akluma System
</x-mail::message>
