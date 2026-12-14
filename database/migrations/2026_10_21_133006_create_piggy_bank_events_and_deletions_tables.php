<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * piggy_bank_events is an append-only log of piggy bank state changes (#472): pauses,
     * resumes, cancellations, completions and skips, which otherwise keep only their current
     * value. event_type and actor_type are strings constrained by PHP enums, so a new type
     * needs no migration. Rows are never updated, so there is no updated_at. Events cascade
     * with their piggy bank; actor_user_id is set to null instead, so removing an admin does
     * not erase what they did to someone else's piggy bank.
     *
     * piggy_bank_deletions counts single piggy bank deletes (#839). It has no foreign key on
     * purpose: a row must survive the cascade it records, and it holds no personal data.
     */
    public function up(): void
    {
        Schema::create('piggy_bank_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('piggy_bank_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scheduled_saving_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_type', 64);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_type', 16)->default('user');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['piggy_bank_id', 'created_at']);
            $table->index(['event_type', 'created_at']);
        });

        Schema::create('piggy_bank_deletions', function (Blueprint $table) {
            $table->id();
            $table->date('deleted_on');
            $table->string('type', 16);
            $table->string('status_at_deletion', 16);
            $table->unsignedInteger('age_days');

            $table->index('deleted_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('piggy_bank_deletions');
        Schema::dropIfExists('piggy_bank_events');
    }
};
