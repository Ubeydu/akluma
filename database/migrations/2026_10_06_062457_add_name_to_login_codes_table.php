<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The optional name typed on the register page travels with the code, not with the
     * browser session, so it survives the email's link opening in another browser (#592).
     */
    public function up(): void
    {
        Schema::table('login_codes', function (Blueprint $table) {
            $table->string('name')->nullable()->after('email');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('login_codes', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }
};
