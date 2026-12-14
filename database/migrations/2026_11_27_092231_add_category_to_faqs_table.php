<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The topic group a FAQ sits under on the public page (#913), holding an
     * App\Enums\FaqCategory value. Nullable because the rows that exist get their group
     * from the next migration, which leaves a row whose question was edited in the admin
     * without one until the admin sets it.
     */
    public function up(): void
    {
        Schema::table('faqs', function (Blueprint $table) {
            $table->string('category', 20)->nullable()->after('locale');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('faqs', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
