<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A first saving dated the day its plan was created gets no reminder email (#962).
     * Every existing row keeps its reminder.
     */
    public function up(): void
    {
        Schema::table('scheduled_savings', function (Blueprint $table) {
            $table->boolean('skip_reminder')->default(false)->after('notification_attempts');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('scheduled_savings', function (Blueprint $table) {
            $table->dropColumn('skip_reminder');
        });
    }
};
