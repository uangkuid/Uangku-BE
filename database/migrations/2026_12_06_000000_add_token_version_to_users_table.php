<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access tokens are stateless JWTs: revoking the refresh sessions alone leaves every access token
 * already issued valid until it expires. Each token carries the user's token_version (claim `tv`)
 * and EnsureAccessToken rejects a mismatch, so bumping the column ends every outstanding token.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('token_version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('token_version');
        });
    }
};
