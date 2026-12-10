<?php

namespace App\Exceptions;

use RuntimeException;

class DossierHttpException extends RuntimeException
{
    private int $statusCode;

    /** @var array<string, mixed> */
    private array $errors;

    /**
     * @param  array<string, mixed>  $errors
     */
    public function __construct(string $message, int $statusCode = 422, array $errors = [])
    {
        parent::__construct($message, $statusCode);
        $this->statusCode = $statusCode;
        $this->errors = $errors;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, mixed>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
