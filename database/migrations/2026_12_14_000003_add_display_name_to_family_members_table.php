<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A member's name inside the family (docs/encryption.md §9.4): an envelope v3 sealed to the family
 * key, context (family_members, user id, display_name, family id, display_name_revision). The
 * revision only grows, also across leaving and rejoining, so an old envelope never fits again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('family_members', function (Blueprint $table) {
            $table->text('display_name')->nullable();
            $table->unsignedInteger('display_name_revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('family_members', function (Blueprint $table) {
            $table->dropColumn(['display_name', 'display_name_revision']);
        });
    }
};
