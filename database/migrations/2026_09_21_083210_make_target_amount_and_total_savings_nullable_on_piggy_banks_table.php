<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * First half of removing two columns nothing reads (#470). The application stops writing
     * target_amount and total_savings in the same release, and both were NOT NULL with no
     * default, so they have to accept NULL or every new piggy bank fails to insert. The
     * previous release still writes both and keeps working against this schema, which is
     * what keeps an image rollback safe. A later migration drops the columns.
     *
     * Existing values are left untouched.
     */
    public function up(): void
    {
        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->decimal('target_amount', 12, 2)->nullable()->change();
            $table->decimal('total_savings', 12, 2)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Rows created after up() carry NULL in both columns, so they are filled with 0 before
     * NOT NULL is restored.
     */
    public function down(): void
    {
        DB::table('piggy_banks')->whereNull('target_amount')->update(['target_amount' => 0]);
        DB::table('piggy_banks')->whereNull('total_savings')->update(['total_savings' => 0]);

        Schema::table('piggy_banks', function (Blueprint $table) {
            $table->decimal('target_amount', 12, 2)->nullable(false)->change();
            $table->decimal('total_savings', 12, 2)->nullable(false)->change();
        });
    }
};
