<?php

namespace App\Enums;

enum RedisKey: string
{
    case S3 = 's3-cache';
    case FamilyInvitation = 'family-invitation';

    /** invitation id → family id, so an invitation is found from its id alone (QR, preview). */
    case FamilyInvitationId = 'family-invitation-id';

    /** join code → "family id|invitation id", for a code typed without its invitation. */
    case FamilyInviteCode = 'family-invite-code';

    /**
     * family id → a counter bumped whenever a departure cancels the family's invitation. An
     * invitation taken by a transaction that later rolls back is only put back if no cancellation
     * happened since (FamilyServiceImplement::restoreInvitation).
     */
    case FamilyInvitationGeneration = 'family-invitation-gen';
}
