<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The transaction type and category every transfer is stored under. A migration, not a seeder:
 * environments that already hold data need them too, and the seeders add duplicates when run again.
 * The ids are fixed (TransactionType::TRANSFER_ID, Category::TRANSFER_ID).
 */
return new class extends Migration
{
    private const TYPE_ID = '3f0c1a52-6d1e-4b57-9a43-7c2e5d8b1f60';

    private const CATEGORY_ID = '8b7d4e19-2c35-4f6a-b1d8-0e9a6c3f5247';

    public function up(): void
    {
        $timestamps = ['created_at' => now(), 'updated_at' => now()];

        DB::table('transaction_types')->insertOrIgnore([
            'id' => self::TYPE_ID,
            'name' => 'Transfer',
            ...$timestamps,
        ]);

        DB::table('categories')->insertOrIgnore([
            'id' => self::CATEGORY_ID,
            'name' => 'Transfer',
            'transaction_types' => self::TYPE_ID,
            ...$timestamps,
        ]);
    }

    /** Refused by the foreign keys once a transfer was recorded: nothing the users made is dropped. */
    public function down(): void
    {
        DB::table('categories')->where('id', self::CATEGORY_ID)->delete();
        DB::table('transaction_types')->where('id', self::TYPE_ID)->delete();
    }
};
