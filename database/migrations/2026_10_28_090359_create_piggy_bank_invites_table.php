<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Invite links to a shared piggy bank (#576). A link is found by token_hash, the SHA-256
     * of its random token. token_encrypted keeps the token itself, encrypted with the app
     * key, only so the owner can copy a pending link again; it is wiped once the link is
     * used or cancelled, and the row is pruned once the link has expired.
     */
    public function up(): void
    {
        Schema::create('piggy_bank_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('piggy_bank_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label', 50)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->text('token_encrypted')->nullable();
            $table->timestamp('expires_at');
            $table->foreignId('accepted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('piggy_bank_invites');
    }
};
