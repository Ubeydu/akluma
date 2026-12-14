<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Fill users.registration_method for accounts created before #592, only where the
     * answer is certain.
     *
     * An account with a google_id and no password can only have come from Google, and one
     * with a password and no google_id can only have come from the password form. An
     * account with both is either a password user who later linked Google or a Google
     * user who later set a password, and nothing in the table tells those apart, so it
     * stays NULL, which the admin users list shows as "Unknown".
     *
     * The query builder is used rather than Eloquent so the migration does not depend on
     * a model that may change later. Both updates skip rows that already have a value, so
     * a second run is a no-op.
     */
    public function up(): void
    {
        $google = DB::table('users')
            ->whereNull('registration_method')
            ->whereNotNull('google_id')
            ->whereNull('password')
            ->update(['registration_method' => 'google']);

        $password = DB::table('users')
            ->whereNull('registration_method')
            ->whereNull('google_id')
            ->whereNotNull('password')
            ->update(['registration_method' => 'password']);

        if ($google + $password > 0) {
            echo "Backfilled registration_method: {$google} google, {$password} password.".PHP_EOL;
        }
    }

    /**
     * There is no reverse: dropping the column in the previous migration removes the values.
     */
    public function down(): void
    {
        //
    }
};
