<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Statistics page's remembered view (#657): week, month or year, the piggy banks
     * the user unticked, and the figures (put in, taken out, left in closed goals) they
     * switched off. Unticked rather than ticked, so a piggy bank created later shows up
     * without the user having to add it.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('statistics_period', 10)->default('month')->after('piggy_banks_newest_first');
            $table->json('statistics_hidden_piggy_banks')->nullable()->after('statistics_period');
            $table->json('statistics_hidden_series')->nullable()->after('statistics_hidden_piggy_banks');
        });
    }

    /**
     * Reverse the migrations. Drops only the columns that exist: statistics_hidden_series was
     * added to this migration after it had run on one development database (#657).
     */
    public function down(): void
    {
        $columns = array_filter(
            ['statistics_period', 'statistics_hidden_piggy_banks', 'statistics_hidden_series'],
            fn (string $column) => Schema::hasColumn('users', $column),
        );

        Schema::table('users', function (Blueprint $table) use ($columns) {
            $table->dropColumn($columns);
        });
    }
};
