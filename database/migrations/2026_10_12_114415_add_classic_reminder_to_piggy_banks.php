<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The optional savings reminder of a classic piggy bank (#680): a fixed amount every week
     * or every month. The matching day reuses reminder_weekday (weeks) or
     * reminder_day_of_month (months), so only the amount, the rhythm, the switch and the time
     * the rule last changed are new columns. classic_reminder_frequency holds the
     * ScheduleDateHelper literals weeks or months, never selected_frequency, which the
     * schedule code reads. Scheduled piggy banks never write these columns.
     *
     * classic_reminder_sends is a send log, one row per piggy bank per due date, written when
     * a reminder is due and never in advance. The unique key makes a second send for the same
     * day impossible.
     */
    public function up(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->decimal('classic_reminder_amount', 12, 2)->nullable()->after('classic_target');
            $table->string('classic_reminder_frequency')->nullable()->after('classic_reminder_amount');
            $table->boolean('classic_reminder_enabled')->default(false)->after('classic_reminder_frequency');
            $table->timestamp('classic_reminder_changed_at')->nullable()->after('classic_reminder_enabled');
        });

        Schema::create('classic_reminder_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('piggy_bank_id')->constrained()->cascadeOnDelete();
            $table->date('due_on');
            $table->decimal('amount', 12, 2);
            $table->json('notification_statuses')->nullable();
            $table->json('notification_attempts')->nullable();
            $table->timestamps();

            $table->unique(['piggy_bank_id', 'due_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('classic_reminder_sends');

        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->dropColumn([
                'classic_reminder_amount',
                'classic_reminder_frequency',
                'classic_reminder_enabled',
                'classic_reminder_changed_at',
            ]);
        });
    }
};
