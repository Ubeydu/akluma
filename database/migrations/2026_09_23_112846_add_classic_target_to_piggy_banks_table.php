<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The optional target of a classic piggy bank (#594). Used on classic piggy banks only;
     * NULL means the piggy bank has no target, which is every classic piggy bank created
     * before this column existed. Scheduled piggy banks keep their goal in final_total and
     * uptodate_final_total and never write this column. Read it through
     * PiggyBank::current_goal, not directly.
     */
    public function up(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->decimal('classic_target', 12, 2)->nullable()->after('uptodate_final_total');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->dropColumn('classic_target');
        });
    }
};
