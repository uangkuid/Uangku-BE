<?php

namespace App\Http\Resources\Models;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PasskeyResource extends JsonResource
{
    /**
     * A passkey as its owner sees it: neither its public key nor the wrapped keys.
     *
     * @return array{id: string, credential_id: string, name: string, created_at: ?string, last_used_at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'credential_id' => $this->credential_id,
            'name' => $this->name,
            'created_at' => $this->created_at?->timezone('Asia/Jakarta')->toIso8601String(),
            'last_used_at' => $this->last_used_at?->timezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
