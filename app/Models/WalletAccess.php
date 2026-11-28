<?php

namespace App\Models;

use App\Enums\FamilyMemberStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletAccess extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'users',
        'wallets',
        'is_active',
        'role',
    ];

    /**
     * Accesses that grant something right now: active, and for a family wallet
     * also backed by an active membership of that family. Check this instead of
     * `is_active` alone, which says nothing about the membership.
     */
    public function scopeUsable(Builder $query): void
    {
        $query->where('wallet_accesses.is_active', true)
            ->whereHas('wallet', function (Builder $wallet) {
                $wallet->where(function (Builder $owner) {
                    $owner->whereNull('wallets.families')
                        ->orWhereExists(function ($member) {
                            $member->from('family_members')
                                ->whereColumn('family_members.family', 'wallets.families')
                                ->whereColumn('family_members.user', 'wallet_accesses.users')
                                ->where('family_members.status', FamilyMemberStatus::Active);
                        });
                });
            });
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallets');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'users');
    }
}
