<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Someone who held the family key has gone (revoked or left): they may still have the key on a
 * device, so the family should rotate. Set by the departure, cleared by the next rotation commit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('family_keys', function (Blueprint $table) {
            $table->timestamp('rotation_required_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('family_keys', function (Blueprint $table) {
            $table->dropColumn('rotation_required_at');
        });
    }
};
