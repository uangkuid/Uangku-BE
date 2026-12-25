<?php

namespace App\Http\Resources\Models;

use App\Enums\RoleWallet;
use App\Enums\WalletStatus;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * `family_id` and `key_version` say which key opens the envelopes: the family key at that
     * version, or the caller's own key when both are null. `role` is the caller's wallet role.
     * `can_request_delete`: the caller may ask for this wallet to be deleted; `delete_requested`:
     * it was asked and staff has not decided.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $this->role instanceof BackedEnum ? $this->role->value : $this->role;
        $deleteRequested = (bool) $this->wallet->delete_requested;

        return [
            'id' => $this->wallets,
            'name' => $this->wallet->name,
            'amount' => $this->wallet->amount,
            'revision' => $this->wallet->revision,
            'type' => $this->wallet->type,
            'status' => $this->wallet->status,
            'family_id' => $this->wallet->families,
            'key_version' => $this->wallet->families !== null ? $this->wallet->familyKey?->key_version : null,
            'role' => $role,
            'delete_requested' => $deleteRequested,
            'can_request_delete' => ! $deleteRequested
                && ! $this->wallet->has_transactions
                && $this->wallet->status === WalletStatus::Inactive->value
                && $role === RoleWallet::Admin->value,
            'created_at' => optional($this->wallet->created_at)->timezone('Asia/Jakarta')->toIso8601String(),
            'updated_at' => optional($this->wallet->updated_at)->timezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
