<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('piggy_banks_hide_non_active')->default(false)->after('preferred_piggy_bank_type');
            $table->boolean('piggy_banks_newest_first')->default(true)->after('piggy_banks_hide_non_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['piggy_banks_hide_non_active', 'piggy_banks_newest_first']);
        });
    }
};
