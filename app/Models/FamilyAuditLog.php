<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Audit trail of a family's membership and key events (docs/handover-reply.md §4.2). Append-only.
 * Metadata holds ids and versions only: never key material, envelopes or anything sealed.
 */
class FamilyAuditLog extends BaseModel
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const JOINED = 'member.joined';

    public const LEFT = 'member.left';

    public const REVOKED = 'member.revoked';

    public const ADMIN_GRANTED = 'admin.granted';

    public const ADMIN_REVOKED = 'admin.revoked';

    public const KEY_GRANTED = 'key.granted';

    public const KEY_SELF_GRANTED = 'key.self_granted';

    public const INVITED = 'invitation.created';

    public const SECRET_WRAP_READ = 'secret_wrap.read';

    public const SECRET_CHANGED = 'secret.changed';

    public const ROTATION_COMMITTED = 'rotation.committed';

    public const ROTATION_ABORTED = 'rotation.aborted';

    protected $fillable = [
        'family',
        'actor',
        'action',
        'target',
        'metadata',
        'ip_address',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    /**
     * @param  array<string, scalar|null>  $metadata  ids and versions only
     */
    public static function record(string $familyId, string $action, ?string $actorId, ?string $targetId = null, array $metadata = []): self
    {
        return static::create([
            'family' => $familyId,
            'actor' => $actorId,
            'action' => $action,
            'target' => $targetId,
            'metadata' => $metadata ?: null,
            'ip_address' => request()?->ip(),
            'created_at' => now(),
        ]);
    }
}
