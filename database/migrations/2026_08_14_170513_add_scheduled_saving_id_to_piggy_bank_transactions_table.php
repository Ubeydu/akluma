<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Links a transaction to the instalment it paid. NULL is the normal case and means
     * the money movement was not a scheduled instalment, so every classic piggy bank
     * transaction stays NULL. Only 'scheduled_add' rows ever carry a value.
     *
     * Written forward-only: existing rows are left NULL rather than backfilled. The
     * pairing was previously inferred by matching scheduled_for against saving_date,
     * and that inference decays because both ReminderDayService and resumePiggyBank
     * rewrite saving_date in place without touching the transactions pointing at it.
     */
    public function up(): void
    {
        Schema::table('piggy_bank_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('scheduled_saving_id')->nullable()->after('piggy_bank_id');

            $table->foreign('scheduled_saving_id')
                ->references('id')
                ->on('scheduled_savings')
                ->onDelete('set null');

            $table->index('scheduled_saving_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('piggy_bank_transactions', function (Blueprint $table) {
            $table->dropForeign(['scheduled_saving_id']);
            $table->dropIndex(['scheduled_saving_id']);
            $table->dropColumn('scheduled_saving_id');
        });
    }
};
