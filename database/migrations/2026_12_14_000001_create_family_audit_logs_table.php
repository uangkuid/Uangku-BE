<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What members did to a family's membership and keys (join, leave, revoke, key grants, secret wrap
 * downloads, rotations). Append-only, and never holds key material or anything sealed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('family');
            $table->uuid('actor')->nullable();
            $table->string('action', 64);
            $table->uuid('target')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['family', 'created_at']);
            $table->index(['family', 'action']);
            $table->foreign('family')->references('id')->on('families')->cascadeOnDelete();
            $table->foreign('actor')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_audit_logs');
    }
};
