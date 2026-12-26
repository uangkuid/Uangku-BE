<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a session name the refresh token it replaced, so that a client that never got the
 * answer can present that one again for a short while.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('user_seasons', function (Blueprint $table) {
            $table->char('previous_refresh_token_hash', 64)->nullable()->after('refresh_token_hash')->index();
            $table->timestamp('rotated_at')->nullable()->after('previous_refresh_token_hash');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_seasons', function (Blueprint $table) {
            $table->dropIndex(['previous_refresh_token_hash']);
            $table->dropColumn(['previous_refresh_token_hash', 'rotated_at']);
        });
    }
};
