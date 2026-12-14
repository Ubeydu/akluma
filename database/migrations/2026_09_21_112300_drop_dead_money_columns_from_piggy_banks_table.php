<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Second half of removing four columns nothing reads or writes (#470). The release before
     * this one already stopped writing them and made target_amount and total_savings nullable
     * (2026_09_21_083210), so an image rollback to that release stays safe after the drop.
     * Rolling back further, to a release that still writes these columns, breaks creation
     * and every money move.
     *
     * remaining_amount lives on as a model accessor computed from the current goal and the
     * transaction ledger; only the stored copy goes.
     */
    public function up(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->dropColumn(['target_amount', 'extra_savings', 'total_savings', 'remaining_amount']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * Re-adds the columns as they stood before the drop, all nullable, so that rolling back
     * 2026_09_21_083210 afterwards still works. The values are not restored; they exist only
     * in the restore point the deploy writes before migrating.
     */
    public function down(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->decimal('target_amount', 12, 2)->nullable()->after('starting_amount');
            $table->decimal('extra_savings', 12, 2)->nullable()->after('target_amount');
            $table->decimal('total_savings', 12, 2)->nullable()->after('extra_savings');
            $table->decimal('remaining_amount', 12, 2)->nullable()->after('uptodate_final_total');
        });
    }
};
