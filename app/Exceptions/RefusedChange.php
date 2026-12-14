<?php

namespace App\Exceptions;

use Exception;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rolls back the transaction a request ran in (EnsureFamilyWritable) while still sending its own,
 * non-successful response.
 */
class RefusedChange extends Exception
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('The change was refused');
    }
}
