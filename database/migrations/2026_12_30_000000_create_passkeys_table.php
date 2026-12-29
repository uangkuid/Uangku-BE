<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Passkeys that sign in and open the data (docs/encryption.md §11.2). The two wrapped keys are
 * sealed by the client with a secret that only the passkey gives out. No soft deletes: removing a
 * passkey has to remove them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('users');
            $table->string('name', 40);
            $table->text('credential_id');
            // Credential ids can be longer than an index allows.
            $table->char('credential_id_hash', 64)->unique();
            $table->json('credential');
            $table->text('wrapped_private_key');
            $table->text('wrapped_sign_private_key');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->foreign('users')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
