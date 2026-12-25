<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Wallet extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'id',
        'name',
        'amount',
        'revision',
        'created_by',
        'families',
        'type',
        'status',
    ];

    public function accesses(): HasMany
    {
        return $this->hasMany(WalletAccess::class, 'wallets');
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'families');
    }

    /** The key of the wallet's family (none for a personal wallet). */
    public function familyKey(): HasOne
    {
        return $this->hasOne(FamilyKey::class, 'family', 'families');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'wallets');
    }

    public function deletionRequest(): HasOne
    {
        return $this->hasOne(WalletDeletionRequest::class, 'wallet');
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'wallets');
    }
}
