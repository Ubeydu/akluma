<?php

namespace App\Services;

use App\Models\LoginCode;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Issues and checks the 6-digit codes behind email sign-in (#592).
 *
 * Only an HMAC of each code is stored, keyed with APP_KEY, so a leaked table is useless
 * without the key. A slow hash such as bcrypt is unnecessary because guessing is bounded
 * by the attempt cap: 5 codes an hour, 5 attempts each, is 25 guesses an hour against a
 * space of 1,000,000. Nothing here looks at the users table, so issuing a code behaves
 * the same whether or not an account exists for the email.
 */
class LoginCodeService
{
    public const CODE_LIFETIME_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_COOLDOWN_SECONDS = 180;

    public const MAX_CODES_PER_HOUR = 5;

    /**
     * Create a code for the email. The plain code is returned for the email only; the row
     * lets the email's link point at this code without putting the address in a URL.
     *
     * Any earlier unused code for the same email stops working.
     *
     * The optional name from the register page is stored with the code, so it reaches the
     * new account whichever browser the code is typed in. A code sent without a name, such
     * as a resend, keeps the name given for this email within the last hour.
     *
     * @return array{code: string, loginCode: LoginCode}
     *
     * @throws ValidationException when the cooldown or the hourly cap is hit
     */
    public function issue(string $email, ?string $name = null): array
    {
        $email = $this->normalizeEmail($email);
        $name = trim((string) $name) ?: null;

        $latest = LoginCode::where('email', $email)->latest('id')->first();

        if ($latest && $latest->created_at->gt(now()->subSeconds(self::RESEND_COOLDOWN_SECONDS))) {
            throw ValidationException::withMessages(['email' => __('login_code_cooldown')]);
        }

        $issuedLastHour = LoginCode::where('email', $email)
            ->where('created_at', '>', now()->subHour())
            ->count();

        if ($issuedLastHour >= self::MAX_CODES_PER_HOUR) {
            throw ValidationException::withMessages(['email' => __('login_code_hourly_limit')]);
        }

        $name ??= LoginCode::where('email', $email)
            ->where('created_at', '>', now()->subHour())
            ->whereNotNull('name')
            ->latest('id')
            ->value('name');

        LoginCode::where('email', $email)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $loginCode = LoginCode::create([
            'email' => $email,
            'name' => $name,
            'code_hash' => $this->hash($code),
            'expires_at' => now()->addMinutes(self::CODE_LIFETIME_MINUTES),
        ]);

        return ['code' => $code, 'loginCode' => $loginCode];
    }

    /**
     * The name stored with the email's newest code: after a successful verify, the code
     * that was just used.
     */
    public function nameForLatestCode(string $email): ?string
    {
        return LoginCode::where('email', $this->normalizeEmail($email))->latest('id')->value('name');
    }

    /**
     * Whether this row is still the email's live code: not used up, not expired and not
     * replaced by a newer code.
     */
    public function isLive(LoginCode $loginCode): bool
    {
        return $this->liveCode($loginCode->email)?->is($loginCode) ?? false;
    }

    /**
     * Seconds until the email may ask for another code, zero when it already may. The code
     * screen uses it to start its resend countdown where the server's cooldown really is.
     */
    public function secondsUntilResend(string $email): int
    {
        $latest = LoginCode::where('email', $this->normalizeEmail($email))->latest('id')->first();

        if (! $latest) {
            return 0;
        }

        return max(0, self::RESEND_COOLDOWN_SECONDS - (int) $latest->created_at->diffInSeconds(now()));
    }

    /**
     * Whether the code matches the newest live code for the email. A match uses the code up.
     *
     * Anything that is not a digit is dropped first, so a pasted "482 913" or "482-913"
     * works. Every check counts as an attempt, and the fifth wrong one uses the code up.
     * The attempt and the consumption are conditional updates, so two requests racing
     * on the same code cannot both pass and cannot push past the attempt cap.
     */
    public function verify(string $email, string $code): bool
    {
        $loginCode = $this->liveCode($this->normalizeEmail($email));

        if (! $loginCode) {
            return false;
        }

        $counted = LoginCode::whereKey($loginCode->id)
            ->whereNull('consumed_at')
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->increment('attempts');

        if (! $counted) {
            return false;
        }

        $digits = preg_replace('/\D/', '', $code);

        if (strlen($digits) === 6 && hash_equals($loginCode->code_hash, $this->hash($digits))) {
            return LoginCode::whereKey($loginCode->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]) === 1;
        }

        LoginCode::whereKey($loginCode->id)
            ->whereNull('consumed_at')
            ->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->update(['consumed_at' => now()]);

        return false;
    }

    /**
     * How many attempts the newest live code for the email has left. Zero means the user
     * needs a new code, because there is no live code or it was used up.
     */
    public function attemptsLeft(string $email): int
    {
        $loginCode = $this->liveCode($this->normalizeEmail($email));

        return $loginCode ? max(0, self::MAX_ATTEMPTS - $loginCode->attempts) : 0;
    }

    private function liveCode(string $email): ?LoginCode
    {
        return LoginCode::where('email', $email)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
    }

    private function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, config('app.key'));
    }
}
