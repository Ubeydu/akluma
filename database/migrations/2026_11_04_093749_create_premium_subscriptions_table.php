<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Where each paid subscription stands (#985), written by the provider's subscription
     * webhooks and read for wording on the Pricing, Profile and admin pages. hasPremium()
     * never reads it. last_event_at lets a late, older event be skipped.
     */
    public function up(): void
    {
        Schema::create('premium_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('provider');
            $table->string('provider_subscription_id');
            $table->string('provider_customer_id')->nullable();
            $table->string('status');
            $table->dateTime('next_billed_at')->nullable();
            $table->dateTime('scheduled_cancel_at')->nullable();
            $table->dateTime('cancel_requested_at')->nullable();
            $table->dateTime('past_due_since')->nullable();
            $table->dateTime('last_event_at');
            $table->timestamps();

            $table->unique(['provider', 'provider_subscription_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('premium_subscriptions');
    }
};
