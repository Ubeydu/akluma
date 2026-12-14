<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Shared piggy banks (#576). piggy_bank_members holds everyone in a piggy bank besides
     * its owner, who stays piggy_banks.user_id. piggy_banks.shared_at is set when the first
     * person joins and is never cleared, even after every member has left: the Shared
     * label, the vault lock and the dashboard and Saving load exclusions all follow it.
     */
    public function up(): void
    {
        Schema::create('piggy_bank_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('piggy_bank_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('joined_at');

            $table->unique(['piggy_bank_id', 'user_id']);
        });

        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->timestamp('shared_at')->nullable()->after('cancelled_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->dropColumn('shared_at');
        });

        Schema::dropIfExists('piggy_bank_members');
    }
};
