<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Family Secret Key (docs/encryption.md §9.2): a second wrap of the family private key under a key
 * derived from a secret the members hold (secret_wrapped_private_key, AES-GCM, for the stored
 * key_version and secret_generation), and that derived key sealed to the family key (secret_kek,
 * envelope v3) so an admin can wrap the next key_version without typing the secret again.
 * secret_generation 0 means the family has no Family Secret Key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('family_keys', function (Blueprint $table) {
            $table->text('secret_wrapped_private_key')->nullable();
            $table->text('secret_kek')->nullable();
            $table->unsignedInteger('secret_generation')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('family_keys', function (Blueprint $table) {
            $table->dropColumn(['secret_wrapped_private_key', 'secret_kek', 'secret_generation']);
        });
    }
};
