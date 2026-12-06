<?php

namespace App\Exceptions;

use Exception;

/**
 * An update named a revision other than stored + 1 (docs/encryption.md §4.3): the client sealed
 * its envelope against a stale copy, or a second writer got there first. Answer 409 so the client
 * re-reads the row and seals again for the new revision.
 */
class RevisionConflictException extends Exception
{
    public function __construct(public readonly int $currentRevision)
    {
        parent::__construct("Revision conflict: the stored revision is {$currentRevision}, send ".($currentRevision + 1).'.');
    }
}
