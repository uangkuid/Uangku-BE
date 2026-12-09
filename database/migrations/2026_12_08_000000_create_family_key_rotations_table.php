<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A family key rotation in progress (docs/encryption.md §9): while a row exists and has not
 * expired, the family's data is locked for writing (423) and the starting admin re-seals it to
 * the candidate key. At most one per family.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_key_rotations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('family')->unique();
            $table->uuid('started_by');
            $table->unsignedInteger('key_version');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->foreign('family')->references('id')->on('families')->cascadeOnDelete();
            $table->foreign('started_by')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_key_rotations');
    }
};
