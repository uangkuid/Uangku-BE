<?php

namespace App\Exceptions;

use Exception;

/**
 * A write to a transfer was built on an older revision of one or both of its sides. They are counted
 * apart, since a family key rotation only raises the family side's. Answer 409 with both.
 */
class TransferConflictException extends Exception
{
    /**
     * @param  array{out: int, in: int}  $currentRevisions
     */
    public function __construct(public readonly array $currentRevisions)
    {
        parent::__construct("Revision conflict: the stored revisions are {$currentRevisions['out']} (out) and {$currentRevisions['in']} (in).");
    }
}
