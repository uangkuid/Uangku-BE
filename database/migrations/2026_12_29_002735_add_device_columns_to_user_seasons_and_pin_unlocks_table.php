<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns a session row into something the user can recognise and sign out: a `session_id` that
 * survives token rotation, a device label, when it was opened and last used, and `revoked_at`,
 * which keeps a signed-out session around so its refresh token is not taken for a stolen one.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('user_seasons', function (Blueprint $table) {
            $table->uuid('session_id')->nullable()->after('users')->index();
            $table->string('device_name', 60)->nullable()->after('session_id');
            $table->string('device_type', 10)->nullable()->after('device_name');
            $table->timestamp('signed_in_at')->nullable()->after('device_type');
            $table->timestamp('last_used_at')->nullable()->after('signed_in_at');
            $table->timestamp('expires_at')->nullable()->after('last_used_at')->index();
            $table->timestamp('revoked_at')->nullable()->after('expires_at');
        });

        Schema::table('pin_unlocks', function (Blueprint $table) {
            $table->uuid('session_id')->nullable()->after('users');
        });

        $this->backfillSessions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // A signed-out session would look like a live one without `revoked_at`.
        DB::table('user_seasons')->whereNotNull('revoked_at')->delete();

        Schema::table('pin_unlocks', function (Blueprint $table) {
            $table->dropColumn('session_id');
        });

        Schema::table('user_seasons', function (Blueprint $table) {
            $table->dropIndex(['session_id']);
            $table->dropIndex(['expires_at']);
            $table->dropColumn([
                'session_id',
                'device_name',
                'device_type',
                'signed_in_at',
                'last_used_at',
                'expires_at',
                'revoked_at',
            ]);
        });
    }

    /**
     * Existing sessions keep working: the next refresh puts `sid` in their tokens. The dates are
     * those of the last rotation, the best that was recorded. The device is named at that refresh.
     */
    private function backfillSessions(): void
    {
        $lifetimeDays = (int) config('jwt.refresh_token_ttl_days');

        DB::table('user_seasons')
            ->select('id', 'created_at')
            ->whereNull('session_id')
            ->chunkById(500, function ($sessions) use ($lifetimeDays) {
                foreach ($sessions as $session) {
                    $createdAt = $session->created_at === null ? now() : Carbon::parse($session->created_at);

                    DB::table('user_seasons')->where('id', $session->id)->update([
                        'session_id' => $session->id,
                        'signed_in_at' => $createdAt,
                        'last_used_at' => $createdAt,
                        'expires_at' => $createdAt->copy()->addDays($lifetimeDays),
                    ]);
                }
            });
    }
};
