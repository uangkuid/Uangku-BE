<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devices that may unlock with the PIN (docs/encryption.md §11.1). `secret` is the server's half of
 * the key that seals the unlockKey on that device; the sealed unlockKey itself never leaves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pin_unlocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('users');
            $table->text('secret');
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->foreign('users')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('user_keys', function (Blueprint $table) {
            $table->unsignedTinyInteger('pin_failed_attempts')->default(0)->after('hashed_pin');
        });
    }

    public function down(): void
    {
        Schema::table('user_keys', function (Blueprint $table) {
            $table->dropColumn('pin_failed_attempts');
        });

        Schema::dropIfExists('pin_unlocks');
    }
};
