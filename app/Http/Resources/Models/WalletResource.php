<?php

namespace App\Http\Resources\Models;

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
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $this->role;

        return [
            'id' => $this->wallets,
            'name' => $this->wallet->name,
            'amount' => $this->wallet->amount,
            'revision' => $this->wallet->revision,
            'type' => $this->wallet->type,
            'status' => $this->wallet->status,
            'family_id' => $this->wallet->families,
            'key_version' => $this->wallet->families !== null ? $this->wallet->familyKey?->key_version : null,
            'role' => $role instanceof BackedEnum ? $role->value : $role,
            'created_at' => optional($this->wallet->created_at)->timezone('Asia/Jakarta')->toIso8601String(),
            'updated_at' => optional($this->wallet->updated_at)->timezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
