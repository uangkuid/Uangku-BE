<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Envelope v3 (docs/encryption.md §4.3): the per-user ECDSA signing keypair and the revision
 * counters that go into every envelope's context, so a stale or moved ciphertext stops opening.
 */
return new class extends Migration
{
    /** Rows updated in place: revision starts at 1 and rises by one per update. */
    private const REVISIONED = ['wallets', 'transactions', 'families'];

    public function up(): void
    {
        Schema::table('user_keys', function (Blueprint $table) {
            $table->text('sign_public_key')->nullable()->after('public_key');
            $table->text('wrapped_sign_private_key')->nullable()->after('private_key');
        });

        foreach (self::REVISIONED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedInteger('revision')->default(1);
            });
        }

        // Snapshots are append-only: revision is the wallet's snapshot sequence (1, 2, ...).
        Schema::table('wallet_snapshots', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(1);
        });

        $this->numberExistingSnapshots();

        // Two concurrent appends after the same snapshot cannot both get the same number.
        Schema::table('wallet_snapshots', function (Blueprint $table) {
            $table->unique(['wallet', 'revision']);
        });

        Schema::table('family_keys', function (Blueprint $table) {
            $table->unsignedInteger('key_version')->default(1)->after('public_key');
        });
    }

    public function down(): void
    {
        Schema::table('family_keys', function (Blueprint $table) {
            $table->dropColumn('key_version');
        });

        Schema::table('wallet_snapshots', function (Blueprint $table) {
            $table->dropUnique(['wallet', 'revision']);
            $table->dropColumn('revision');
        });

        foreach (self::REVISIONED as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('revision');
            });
        }

        Schema::table('user_keys', function (Blueprint $table) {
            $table->dropColumn(['sign_public_key', 'wrapped_sign_private_key']);
        });
    }

    /** Give rows that already exist their place in the sequence, oldest first. */
    private function numberExistingSnapshots(): void
    {
        $wallet = null;
        $sequence = 0;

        foreach (DB::table('wallet_snapshots')->orderBy('wallet')->orderBy('created_at')->orderBy('id')->cursor() as $row) {
            $sequence = $row->wallet === $wallet ? $sequence + 1 : 1;
            $wallet = $row->wallet;

            DB::table('wallet_snapshots')->where('id', $row->id)->update(['revision' => $sequence]);
        }
    }
};
