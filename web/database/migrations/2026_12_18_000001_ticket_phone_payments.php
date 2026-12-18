<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paying for tickets at the door by phone (decision 57). Staff choose "Check them in now" before the
 * buyer has paid, so the purchase remembers it until the payment arrives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_purchases', function (Blueprint $table) {
            $table->boolean('check_in_when_paid')->default(false)->after('total_cents');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_purchases', fn (Blueprint $table) => $table->dropColumn('check_in_when_paid'));
    }
};
