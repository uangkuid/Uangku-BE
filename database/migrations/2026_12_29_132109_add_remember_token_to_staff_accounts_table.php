<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The panel's "remember me" and password reset both write this column.
     */
    public function up(): void
    {
        Schema::table('staff_accounts', function (Blueprint $table) {
            $table->rememberToken()->after('password');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('staff_accounts', function (Blueprint $table) {
            $table->dropRememberToken();
        });
    }
};
