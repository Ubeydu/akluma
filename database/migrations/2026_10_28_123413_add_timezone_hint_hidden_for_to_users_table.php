<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The device time zone whose mismatch hint the user hid on the piggy bank pages (#495).
     * A device reporting any other zone shows the hint again, and saving a new time zone on
     * the Profile page clears it. Null means nothing is hidden.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('timezone_hint_hidden_for', 64)->nullable()->after('timezone');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('timezone_hint_hidden_for');
        });
    }
};
