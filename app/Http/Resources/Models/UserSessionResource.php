<?php

namespace App\Http\Resources\Models;

use App\Http\Middleware\EnsureAccessToken;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserSessionResource extends JsonResource
{
    /**
     * A signed-in device as its owner sees it. `id` is the session's `session_id`, which stays
     * the same across token refreshes, and token hashes never leave the server.
     *
     * @return array{id: string, device_name: ?string, device_type: ?string, is_current: bool, signed_in_at: ?string, last_active_at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->session_id,
            'device_name' => $this->device_name,
            'device_type' => $this->device_type,
            'is_current' => $this->session_id === $request->attributes->get(EnsureAccessToken::SESSION_ID),
            'signed_in_at' => optional($this->signed_in_at)->timezone('Asia/Jakarta')->toIso8601String(),
            'last_active_at' => optional($this->last_used_at)->timezone('Asia/Jakarta')->toIso8601String(),
        ];
    }
}
