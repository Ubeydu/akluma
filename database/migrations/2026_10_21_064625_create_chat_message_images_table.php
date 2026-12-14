<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The pictures sent with a support chat message (#771), at most three per message.
     * path is the file on the default disk, under the conversation's image folder (see
     * ChatConversation::imageDirectory()). The rows go with their message through the
     * cascade; the files are removed with the user's folder, the guest prune, or the
     * 90-day expiry.
     */
    public function up(): void
    {
        Schema::create('chat_message_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_message_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chat_message_images');
    }
};
