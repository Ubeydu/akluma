<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One support chat conversation per user or per guest (#771). A user's conversation has
     * user_id and is deleted with the account. A guest's has guest_email and the random token
     * kept in the guest's cookie, twice: guest_token_hash (sha256) to find the conversation,
     * and guest_token encrypted with APP_KEY, so the signed link in a reply email can put the
     * same token on another device without logging out the first one.
     * opened_from_path is the page the chat was first opened on, without the locale prefix.
     */
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->string('guest_email')->nullable();
            $table->string('guest_token_hash', 64)->nullable()->unique();
            $table->text('guest_token')->nullable();
            $table->string('locale', 5);
            $table->string('opened_from_path')->nullable();
            $table->string('opened_from_route')->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamp('user_last_read_at')->nullable();
            $table->timestamp('admin_last_read_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chat_conversations');
    }
};
