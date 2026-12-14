<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * One row per (user, currency, period). No column carries a database default on
     * purpose: a fresh model would read null for a defaulted column, which is the trap
     * dev-notes/codebase-notes/model-attribute-defaults.md records.
     */
    public function up(): void
    {
        Schema::create('user_incomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('currency', 3);
            $table->string('period');
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['user_id', 'currency', 'period']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_incomes');
    }
};
