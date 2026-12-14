<?php

use App\Models\LoginCode;
use App\Services\LoginCodeService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-10-02 12:00:00');
    $this->service = app(LoginCodeService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * The message a ValidationException carries for the email field, or null when none was thrown.
 */
function loginCodeIssueError(LoginCodeService $service, string $email): ?string
{
    try {
        $service->issue($email);
    } catch (ValidationException $e) {
        return $e->errors()['email'][0] ?? null;
    }

    return null;
}

test('issue returns six digits and stores only a keyed hash with a 10 minute expiry', function () {
    $code = $this->service->issue('ayse@example.com')['code'];

    $row = LoginCode::sole();

    expect($code)->toMatch('/^\d{6}$/')
        ->and($row->code_hash)->not->toContain($code)
        ->and($row->code_hash)->toBe(hash_hmac('sha256', $code, config('app.key')))
        ->and($row->expires_at->equalTo(now()->addMinutes(10)))->toBeTrue()
        ->and($row->attempts)->toBe(0)
        ->and($row->consumed_at)->toBeNull();
});

test('issue stores the email lowercased and trimmed', function () {
    $this->service->issue('  Ayse@Example.COM ');

    expect(LoginCode::sole()->email)->toBe('ayse@example.com');
});

test('the right code verifies once and is then used up', function () {
    $code = $this->service->issue('ayse@example.com')['code'];

    expect($this->service->verify('ayse@example.com', $code))->toBeTrue()
        ->and($this->service->verify('ayse@example.com', $code))->toBeFalse()
        ->and(LoginCode::sole()->consumed_at)->not->toBeNull();
});

test('verify ignores case and spaces in the email', function () {
    $code = $this->service->issue('ayse@example.com')['code'];

    expect($this->service->verify(' AYSE@example.com', $code))->toBeTrue();
});

test('a pasted code with spaces, a dash or padding still verifies', function (string $format) {
    $code = $this->service->issue('ayse@example.com')['code'];
    $pasted = sprintf($format, substr($code, 0, 3), substr($code, 3));

    expect($this->service->verify('ayse@example.com', $pasted))->toBeTrue();
})->with([
    'space' => '%s %s',
    'dash' => ' %s-%s ',
    'newline' => "%s%s\n",
]);

test('a wrong code fails and counts as an attempt', function () {
    $code = $this->service->issue('ayse@example.com')['code'];
    $wrong = $code === '000000' ? '111111' : '000000';

    expect($this->service->verify('ayse@example.com', $wrong))->toBeFalse()
        ->and($this->service->attemptsLeft('ayse@example.com'))->toBe(4)
        ->and(LoginCode::sole()->consumed_at)->toBeNull();
});

test('five wrong attempts use the code up, so even the right code then fails', function () {
    $code = $this->service->issue('ayse@example.com')['code'];
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 5) as $attempt) {
        expect($this->service->verify('ayse@example.com', $wrong))->toBeFalse();
    }

    expect(LoginCode::sole()->consumed_at)->not->toBeNull()
        ->and($this->service->attemptsLeft('ayse@example.com'))->toBe(0)
        ->and($this->service->verify('ayse@example.com', $code))->toBeFalse()
        ->and(LoginCode::sole()->attempts)->toBe(5);
});

test('the right code on the fifth attempt still works', function () {
    $code = $this->service->issue('ayse@example.com')['code'];
    $wrong = $code === '000000' ? '111111' : '000000';

    foreach (range(1, 4) as $attempt) {
        $this->service->verify('ayse@example.com', $wrong);
    }

    expect($this->service->verify('ayse@example.com', $code))->toBeTrue();
});

test('a code that is too short or too long fails without matching', function (string $input) {
    $this->service->issue('ayse@example.com');

    expect($this->service->verify('ayse@example.com', $input))->toBeFalse();
})->with(['12345', '1234567', '', 'abcdef']);

test('a code stops working after 10 minutes', function () {
    $code = $this->service->issue('ayse@example.com')['code'];

    Carbon::setTestNow(now()->addMinutes(10)->addSecond());

    expect($this->service->verify('ayse@example.com', $code))->toBeFalse()
        ->and($this->service->attemptsLeft('ayse@example.com'))->toBe(0);
});

test('a code still works just before 10 minutes', function () {
    $code = $this->service->issue('ayse@example.com')['code'];

    Carbon::setTestNow(now()->addMinutes(10)->subSecond());

    expect($this->service->verify('ayse@example.com', $code))->toBeTrue();
});

test('a new code makes the earlier one stop working', function () {
    $first = $this->service->issue('ayse@example.com')['code'];

    Carbon::setTestNow(now()->addSeconds(181));
    $second = $this->service->issue('ayse@example.com')['code'];

    $firstWorks = $first !== $second && $this->service->verify('ayse@example.com', $first);

    expect($firstWorks)->toBeFalse()
        ->and($this->service->verify('ayse@example.com', $second))->toBeTrue();
});

test('a code for one email does not work for another', function () {
    $code = $this->service->issue('ayse@example.com')['code'];

    expect($this->service->verify('mehmet@example.com', $code))->toBeFalse()
        ->and($this->service->verify('ayse@example.com', $code))->toBeTrue();
});

test('verify for an email with no code fails and leaves no attempts', function () {
    expect($this->service->verify('nobody@example.com', '123456'))->toBeFalse()
        ->and($this->service->attemptsLeft('nobody@example.com'))->toBe(0);
});

test('a second code within 3 minutes is refused with the cooldown message', function () {
    app()->setLocale('en');

    $this->service->issue('ayse@example.com');
    Carbon::setTestNow(now()->addSeconds(179));

    expect(loginCodeIssueError($this->service, 'ayse@example.com'))
        ->toBe('You can ask for a new code in a few minutes.')
        ->and(LoginCode::count())->toBe(1);
});

test('a second code after 3 minutes is allowed', function () {
    $this->service->issue('ayse@example.com');
    Carbon::setTestNow(now()->addSeconds(181));

    expect(loginCodeIssueError($this->service, 'ayse@example.com'))->toBeNull()
        ->and(LoginCode::count())->toBe(2);
});

test('the cooldown is per email', function () {
    $this->service->issue('ayse@example.com');

    expect(loginCodeIssueError($this->service, 'mehmet@example.com'))->toBeNull();
});

test('a sixth code within an hour is refused, and allowed again once the hour has passed', function () {
    app()->setLocale('en');
    $start = now()->copy();

    foreach (range(0, 4) as $i) {
        Carbon::setTestNow($start->copy()->addMinutes($i * 4));
        expect(loginCodeIssueError($this->service, 'ayse@example.com'))->toBeNull();
    }

    Carbon::setTestNow($start->copy()->addMinutes(30));
    expect(loginCodeIssueError($this->service, 'ayse@example.com'))
        ->toBe('You asked for too many codes. Please try again in an hour.');

    Carbon::setTestNow($start->copy()->addMinutes(60)->addSecond());
    expect(loginCodeIssueError($this->service, 'ayse@example.com'))->toBeNull();
});

test('issue returns the stored row with the code', function () {
    $issued = $this->service->issue('ayse@example.com');

    expect($issued['loginCode']->is(LoginCode::sole()))->toBeTrue()
        ->and($issued['code'])->toMatch('/^\d{6}$/');
});

test('a row is live until it is used, expires or is replaced', function () {
    $first = $this->service->issue('ayse@example.com');

    expect($this->service->isLive($first['loginCode']))->toBeTrue();

    Carbon::setTestNow(now()->addSeconds(181));
    $second = $this->service->issue('ayse@example.com');

    expect($this->service->isLive($first['loginCode']))->toBeFalse()
        ->and($this->service->isLive($second['loginCode']))->toBeTrue();

    $this->service->verify('ayse@example.com', $second['code']);

    expect($this->service->isLive($second['loginCode']))->toBeFalse();
});

test('an expired row is not live', function () {
    $issued = $this->service->issue('ayse@example.com');

    Carbon::setTestNow(now()->addMinutes(11));

    expect($this->service->isLive($issued['loginCode']))->toBeFalse();
});

test('the resend countdown counts down from 3 minutes to zero', function () {
    expect($this->service->secondsUntilResend('ayse@example.com'))->toBe(0);

    $this->service->issue('ayse@example.com');
    expect($this->service->secondsUntilResend('ayse@example.com'))->toBe(180);

    Carbon::setTestNow(now()->addSeconds(135));
    expect($this->service->secondsUntilResend('AYSE@example.com'))->toBe(45);

    Carbon::setTestNow(now()->addSeconds(60));
    expect($this->service->secondsUntilResend('ayse@example.com'))->toBe(0);
});

test('a name given with the code is stored with it, trimmed, and an empty name is stored as none', function () {
    $this->service->issue('named@example.com', '  Ayşe Yılmaz ');
    $this->service->issue('blank@example.com', '   ');

    expect(LoginCode::where('email', 'named@example.com')->value('name'))->toBe('Ayşe Yılmaz')
        ->and(LoginCode::where('email', 'blank@example.com')->value('name'))->toBeNull();
});

test('a resend without a name keeps the name given within the last hour', function () {
    $this->service->issue('ayse@example.com', 'Ayşe');

    Carbon::setTestNow(now()->addSeconds(181));
    $this->service->issue('ayse@example.com');

    expect($this->service->nameForLatestCode('ayse@example.com'))->toBe('Ayşe');
});

test('a name older than an hour is not carried to a new code', function () {
    $this->service->issue('ayse@example.com', 'Ayşe');

    Carbon::setTestNow(now()->addMinutes(61));
    $this->service->issue('ayse@example.com');

    expect($this->service->nameForLatestCode('ayse@example.com'))->toBeNull();
});

test('a new name replaces the earlier one', function () {
    $this->service->issue('ayse@example.com', 'Ayse');

    Carbon::setTestNow(now()->addSeconds(181));
    $this->service->issue('ayse@example.com', 'Ayşe Yılmaz');

    expect($this->service->nameForLatestCode('AYSE@example.com'))->toBe('Ayşe Yılmaz');
});

test('the limit messages exist in every locale', function (string $key) {
    foreach (['en', 'tr', 'fr'] as $locale) {
        expect(json_decode(file_get_contents(base_path("lang/{$locale}.json")), true))->toHaveKey($key);
    }
})->with(['login_code_cooldown', 'login_code_hourly_limit']);
