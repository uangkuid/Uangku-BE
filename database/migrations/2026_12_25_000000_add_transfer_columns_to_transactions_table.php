<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A transfer between two wallets is two transactions sharing a `transfer_id`, one per wallet: each
 * side's envelopes are bound to its own wallet and may be sealed to another key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->uuid('transfer_id')->nullable();
            $table->string('transfer_direction', 3)->nullable();

            // One side of each kind per transfer, also when a request is sent twice.
            $table->unique(['transfer_id', 'transfer_direction']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['transfer_id', 'transfer_direction']);
            $table->dropColumn(['transfer_id', 'transfer_direction']);
        });
    }
};
