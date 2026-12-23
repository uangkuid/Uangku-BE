<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The calendar day a transaction happened, chosen by the user. `created_at` stays the moment it was
 * recorded. A plain date has no timezone, so a day filter cannot shift it to a neighbouring day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->date('transaction_date')->nullable();
        });

        $this->backfillFromCreatedAt();

        // The default is for instances of the previous release that still write while a deployment
        // switches over; this release always sets the date itself, in Jakarta time.
        Schema::table('transactions', function (Blueprint $table) {
            $table->date('transaction_date')->nullable(false)->default(DB::raw('(CURRENT_DATE)'))->change();
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('transaction_date');
        });
    }

    /** Existing rows get the day they were recorded, as users in Jakarta saw it. */
    private function backfillFromCreatedAt(): void
    {
        DB::table('transactions')->select('id', 'created_at')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                $recordedAt = Carbon::parse($row->created_at ?? now(), config('app.timezone'));

                DB::table('transactions')->where('id', $row->id)->update([
                    'transaction_date' => $recordedAt->setTimezone('Asia/Jakarta')->toDateString(),
                ]);
            }
        });
    }
};
