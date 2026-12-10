<?php

namespace App\Exceptions;

use RuntimeException;

class WorkflowAuthorizationException extends RuntimeException
{
    public function __construct(string $message = 'Action workflow non autorisée pour votre rôle.')
    {
        parent::__construct($message, 403);
    }
}
