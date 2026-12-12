<?php

namespace App\Exceptions;

class SlotUnavailableException extends DomainException
{
    public function __construct(string $message = 'La franja solicitada no está disponible.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'SLOT_UNAVAILABLE';
    }

    public function statusCode(): int
    {
        return 409;
    }
}
