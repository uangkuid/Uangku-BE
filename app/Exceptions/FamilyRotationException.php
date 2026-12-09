<?php

namespace App\Exceptions;

use Exception;

/**
 * A family key rotation step refused (docs/encryption.md §9), carrying the HTTP status and the
 * `data` the client needs to recover: 423 + `expires_at` while family data is locked for writing,
 * 409 + `missing` when the commit lacks re-sealed records, 409 + `key_version` for a stale key
 * version, 409 + the record for a stale staged revision, 403 for an admin who did not start it.
 */
class FamilyRotationException extends Exception
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(string $message, public readonly int $status, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}
