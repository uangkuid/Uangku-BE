<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Envelopes re-sealed to a rotation's candidate key, staged until the commit applies them all at
 * once. The family's real rows stay untouched before that, and an aborted or expired rotation
 * leaves nothing behind (the rows go with their rotation).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_key_rotation_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('rotation');
            $table->string('record_table', 32);
            $table->uuid('record_id');
            $table->string('field', 32);
            $table->unsignedInteger('revision');
            $table->text('envelope');
            $table->timestamps();

            $table->unique(['rotation', 'record_table', 'record_id', 'field'], 'family_key_rotation_records_unique');
            $table->foreign('rotation')->references('id')->on('family_key_rotations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_key_rotation_records');
    }
};
