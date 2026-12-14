<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The optional date a classic piggy bank aims for (#1104). Used on classic piggy banks
     * only; NULL means the piggy bank has no date, which is every classic piggy bank created
     * before this column existed. It is a plain calendar date with no time and no timezone,
     * and nothing happens by itself on it. Scheduled piggy banks keep their end date in
     * their savings and never write this column.
     */
    public function up(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->date('classic_target_date')->nullable()->after('classic_target');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->dropColumn('classic_target_date');
        });
    }
};
