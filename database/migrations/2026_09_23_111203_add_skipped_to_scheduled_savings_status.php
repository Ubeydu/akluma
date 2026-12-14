<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A skipped saving keeps its amount as history while that amount is spread over the
     * savings not yet due (#572).
     */
    public function up(): void
    {
        Schema::table('scheduled_savings', function (Blueprint $table) {
            $table->enum('status', ['saved', 'pending', 'skipped'])->default('pending')->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Refuses while skipped rows exist. Turning them back into pending would put their
     * amount back on top of the savings that already absorbed it, inflating the plan.
     */
    public function down(): void
    {
        $skippedCount = DB::table('scheduled_savings')->where('status', 'skipped')->count();

        if ($skippedCount > 0) {
            throw new RuntimeException("Cannot remove the skipped status: {$skippedCount} scheduled savings are skipped.");
        }

        Schema::table('scheduled_savings', function (Blueprint $table) {
            $table->enum('status', ['saved', 'pending'])->default('pending')->change();
        });
    }
};
