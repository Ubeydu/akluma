<x-mail::message>
# A refunded subscription is still running

User **{{ $userId }}** was refunded or charged back, and Akluma removed their Premium. Akluma tried to cancel their subscription at Paddle several times and could not, so Paddle will charge them again at the next renewal.

- Subscription: **{{ $subscriptionId }}**

In the Paddle dashboard, open the subscription and cancel it immediately. Akluma updates the user's pages when Paddle reports the cancellation.

<x-mail::button :url="route('admin.users.show', $userId)">
Open the user in Akluma
</x-mail::button>

Akluma System
</x-mail::message>
