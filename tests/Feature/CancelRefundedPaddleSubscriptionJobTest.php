<?php

use App\Enums\PremiumSubscriptionStatus;
use App\Jobs\CancelRefundedPaddleSubscriptionJob;
use App\Mail\PaddleCancelFailedAlert;
use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
 * CancelRefundedPaddleSubscriptionJob (#1020): after a refund or a chargeback leaves a
 * subscription with no paid period, cancel it at Paddle and mark the row cancelled. Every
 * Paddle call is faked.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-06 12:00:00', 'UTC'));
    config([
        'services.paddle.sandbox' => true,
        'services.paddle.api_key' => 'test-api-key',
        'mail.admin_address' => 'admin@example.com',
    ]);
    Http::preventStrayRequests();
    Mail::fake();

    $this->user = User::factory()->create();
    $this->row = PremiumSubscription::factory()->for($this->user)->create([
        'provider_subscription_id' => 'sub_1',
        'last_event_at' => now()->subMinutes(5),
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function runCancelJob(int $userId): void
{
    app()->call([new CancelRefundedPaddleSubscriptionJob('sub_1', $userId), 'handle']);
}

it('cancels the subscription at Paddle and marks the row cancelled, leaving last_event_at', function () {
    Http::fake(['sandbox-api.paddle.com/subscriptions/sub_1/cancel' => Http::response(['data' => [
        'id' => 'sub_1',
        'status' => 'canceled',
        'scheduled_change' => null,
        'next_billed_at' => null,
    ]])]);
    $lastEventAt = $this->row->last_event_at;

    runCancelJob($this->user->id);

    $row = $this->row->fresh();
    expect($row->status)->toBe(PremiumSubscriptionStatus::Canceled)
        ->and($row->next_billed_at)->toBeNull()
        ->and($row->scheduled_cancel_at)->toBeNull()
        ->and($row->last_event_at->equalTo($lastEventAt))->toBeTrue();
    Http::assertSent(fn (Request $request) => $request->url() === 'https://sandbox-api.paddle.com/subscriptions/sub_1/cancel');
});

it('counts a subscription Paddle already cancelled as done', function (string $code) {
    Http::fake(['sandbox-api.paddle.com/*' => Http::response(['error' => ['type' => 'request_error', 'code' => $code]], 400)]);

    runCancelJob($this->user->id);

    expect($this->row->fresh()->status)->toBe(PremiumSubscriptionStatus::Canceled);
})->with(CancelRefundedPaddleSubscriptionJob::ALREADY_CANCELED_CODES);

it('makes no call when the row is already cancelled', function () {
    $this->row->update(['status' => PremiumSubscriptionStatus::Canceled]);
    Http::fake();

    runCancelJob($this->user->id);

    Http::assertNothingSent();
});

it('makes no call when a paid period from the subscription remains', function () {
    PremiumGrant::factory()->purchase()->for($this->user)->create([
        'provider_subscription_id' => 'sub_1',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonthNoOverflow(),
    ]);
    Http::fake();

    runCancelJob($this->user->id);

    Http::assertNothingSent();
    expect($this->row->fresh()->status)->toBe(PremiumSubscriptionStatus::Active);
});

it('still cancels at Paddle when Akluma has no row for the subscription', function () {
    $this->row->delete();
    Http::fake(['sandbox-api.paddle.com/subscriptions/sub_1/cancel' => Http::response(['data' => ['id' => 'sub_1', 'status' => 'canceled']])]);

    runCancelJob($this->user->id);

    Http::assertSentCount(1);
});

it('throws so the queue retries on any other refusal, an error or no connection', function (Closure $response, string $exception) {
    Http::fake(['sandbox-api.paddle.com/*' => $response]);

    expect(fn () => runCancelJob($this->user->id))->toThrow($exception);
    expect($this->row->fresh()->status)->toBe(PremiumSubscriptionStatus::Active);
})->with([
    'permission' => [fn () => fn () => Http::response(['error' => ['code' => 'forbidden']], 403), RequestException::class],
    'pending refund' => [fn () => fn () => Http::response(['error' => ['code' => 'subscription_outstanding_pending_refund']], 400), RequestException::class],
    'server error' => [fn () => fn () => Http::response(['error' => ['code' => 'internal_error']], 500), RequestException::class],
    'no connection' => [fn () => fn () => throw new ConnectionException('timed out'), ConnectionException::class],
]);

it('emails the admin with ids only after the last try fails', function () {
    (new CancelRefundedPaddleSubscriptionJob('sub_1', $this->user->id))->failed(new RuntimeException('boom'));

    Mail::assertQueued(PaddleCancelFailedAlert::class, fn (PaddleCancelFailedAlert $mail) => $mail->hasTo('admin@example.com')
        && $mail->userId === $this->user->id
        && $mail->subscriptionId === 'sub_1');
});

it('renders the admin email with the user and subscription ids', function () {
    $mail = new PaddleCancelFailedAlert($this->user->id, 'sub_1');

    $mail->assertSeeInHtml('sub_1')
        ->assertSeeInHtml(route('admin.users.show', $this->user->id))
        ->assertHasSubject('Akluma: cancel user '.$this->user->id.'\'s refunded subscription by hand');
});
