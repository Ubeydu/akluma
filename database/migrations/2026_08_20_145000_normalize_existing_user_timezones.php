<?php

use App\Helpers\TimezoneHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Canonicalise timezone values written before the User model normalised them.
     *
     * Four production rows hold deprecated IANA aliases (Asia/Calcutta,
     * America/Buenos_Aires, Asia/Katmandu, America/Indianapolis). Ubuntu 22.04 resolves
     * those, Ubuntu 24.04 does not unless tzdata-legacy is installed, and the Sail image
     * does not install it. Every authenticated page therefore 500s for those users in
     * local development, and would start doing so in production the day the base image
     * moves. See issue #493.
     *
     * The query builder is used rather than Eloquent on purpose: the model's mutator
     * would produce the same result, but a migration should not depend on a model that
     * may be refactored later. Rows are only written when the value actually changes, so
     * this is idempotent and a second run is a no-op.
     */
    public function up(): void
    {
        $changed = 0;
        $unresolvable = 0;

        DB::table('users')
            ->select('id', 'timezone')
            ->whereNotNull('timezone')
            ->orderBy('id')
            ->chunk(100, function ($users) use (&$changed, &$unresolvable) {
                foreach ($users as $user) {
                    $normalized = TimezoneHelper::normalize($user->timezone);

                    if ($normalized === null) {
                        $normalized = 'UTC';
                        $unresolvable++;
                    }

                    if ($normalized === $user->timezone) {
                        continue;
                    }

                    DB::table('users')
                        ->where('id', $user->id)
                        ->update(['timezone' => $normalized]);

                    $changed++;
                }
            });

        if ($changed > 0) {
            echo "Normalized {$changed} user timezone(s); {$unresolvable} were unresolvable and became UTC.".PHP_EOL;
        }
    }

    /**
     * There is no reverse.
     *
     * The original alias is not recoverable: several aliases can map onto one canonical
     * name, so rolling back cannot know whether a row held Asia/Calcutta or Asia/Kolkata.
     * Nothing is lost by leaving the canonical value in place, since it names the same
     * place and the same offset.
     */
    public function down(): void
    {
        //
    }
};
