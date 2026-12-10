<?php

namespace App\Exceptions;

use RuntimeException;

class WorkflowValidationException extends RuntimeException
{
    /** @var array<string, mixed> */
    private array $errors;

    /**
     * @param  array<string, mixed>  $errors
     */
    public function __construct(string $message = 'Les prérequis du workflow ne sont pas remplis.', array $errors = [])
    {
        parent::__construct($message, 422);
        $this->errors = $errors;
    }

    /**
     * @return array<string, mixed>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
