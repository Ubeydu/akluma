<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Every reason someone has Premium, one row per grant (#984). Rows are appended and
     * revoked, never re-dated. The unique (provider, provider_reference) index makes a
     * repeated purchase webhook harmless; gift rows leave both null, which MySQL allows
     * any number of times.
     */
    public function up(): void
    {
        Schema::create('premium_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('source');
            $table->string('provider')->nullable();
            $table->string('provider_reference')->nullable();
            $table->string('provider_subscription_id')->nullable()->index();
            $table->string('campaign')->nullable()->index();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->string('revoke_reason')->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_reference']);
            $table->index(['user_id', 'revoked_at', 'ends_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('premium_grants');
    }
};
