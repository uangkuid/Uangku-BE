<?php

namespace App\Http\Resources\Models;

use App\Repositories\S3\S3Repository;
use BackedEnum;
use Illuminate\Http\Resources\Json\JsonResource;

class FamilyMemberResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * `email` is the server-side ciphertext of the address (deprecated, kept for older clients):
     * show a member by their sealed display_name instead (docs/handover-reply.md §3.1).
     *
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $avatar = null;

        if (! empty($this->users->avatar)) {
            $avatar = app(S3Repository::class)->getData("avatar/{$this->users->id}", $this->users->avatar);
        }

        return [
            'id' => $this->users->id,
            'email' => $this->users->email,
            'avatar' => $avatar,
            'role' => $this->enumValue($this->role),
            'status' => $this->enumValue($this->status),
            'key_status' => $this->has_key ? 'granted' : 'pending',
            // Envelope v3 sealed to the family key (docs/encryption.md §9.4); null until the member sets one.
            'display_name' => $this->display_name,
            'display_name_revision' => (int) $this->display_name_revision,
            'created_at' => optional($this->created_at)->timezone('Asia/Jakarta')->toIso8601String(),
            'updated_at' => optional($this->updated_at)->timezone('Asia/Jakarta')->toIso8601String(),
        ];
    }

    private function enumValue(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
