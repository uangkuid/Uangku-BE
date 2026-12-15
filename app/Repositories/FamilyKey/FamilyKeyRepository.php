<?php

namespace App\Repositories\FamilyKey;

use App\Models\FamilyKey;
use LaravelEasyRepository\Repository;

interface FamilyKeyRepository extends Repository
{
    /**
     * Get a family key by family ID
     */
    public function getFamilyKey(string $familyId): ?FamilyKey;

    /**
     * Flag the family as needing a key rotation: someone who could open the key has gone. The
     * next rotation commit clears it.
     */
    public function markRotationRequired(string $familyId): void;
}
