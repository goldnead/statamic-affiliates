<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the CSV said, and when. The CSV is what gets transferred, so a list
 * whose sum moves afterwards has to book the difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_payouts', function (Blueprint $table) {
            $table->timestamp('exported_at')->nullable();
            $table->integer('exported_cent')->nullable();
        });
    }

    public function down(): void
    {
        // A rollback may find the table already gone.
        if (! Schema::hasTable('affiliate_payouts')) {
            return;
        }

        Schema::table('affiliate_payouts', function (Blueprint $table) {
            $table->dropColumn(['exported_at', 'exported_cent']);
        });
    }
};
