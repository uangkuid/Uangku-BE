<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pending requests of users to have a sleeping, empty wallet deleted. A row lives only while staff
 * has to decide: approving deletes it with the wallet, rejecting or waking the wallet deletes it
 * alone. The history is in `audit_logs`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_deletion_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('wallet')->unique();
            $table->uuid('requested_by');
            $table->string('status', 16);
            $table->timestamps();

            $table->foreign('wallet')->references('id')->on('wallets')->cascadeOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_deletion_requests');
    }
};
