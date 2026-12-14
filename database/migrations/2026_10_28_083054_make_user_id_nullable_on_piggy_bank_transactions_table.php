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
     * A ledger row's user_id is the person who moved the money (#576). Once members of a
     * shared piggy bank write rows into a piggy bank they do not own, a cascade on user
     * delete would remove a former member's rows and silently change the balance everyone
     * else sees. The column becomes nullable and the key sets it to null instead, as
     * piggy_bank_events.actor_user_id already does. No existing row changes.
     */
    public function up(): void
    {
        Schema::table('piggy_bank_transactions', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('piggy_bank_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Refuses while any row has lost its user: making the column required again would
     * mean deleting those rows, and with them part of a piggy bank's balance.
     */
    public function down(): void
    {
        if (DB::table('piggy_bank_transactions')->whereNull('user_id')->exists()) {
            throw new RuntimeException('piggy_bank_transactions has rows with a null user_id. Rolling back would need them deleted, which changes balances.');
        }

        Schema::table('piggy_bank_transactions', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('piggy_bank_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->onDelete('cascade');
        });
    }
};
