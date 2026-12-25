<?php

namespace App\Models;

use App\Enums\WalletDeletionRequestStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletDeletionRequest extends BaseModel
{
    use HasUuids;

    protected $fillable = [
        'wallet',
        'requested_by',
        'status',
    ];

    protected function casts(): array
    {
        return ['status' => WalletDeletionRequestStatus::class];
    }

    /** Named after the table, not the column: `wallet` holds the id. */
    public function targetWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
