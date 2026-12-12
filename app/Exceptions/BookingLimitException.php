<?php

namespace App\Exceptions;

class BookingLimitException extends DomainException
{
    public function __construct(string $message = 'Has alcanzado el límite máximo de reservas futuras activas.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'BOOKING_LIMIT_EXCEEDED';
    }

    public function statusCode(): int
    {
        return 422;
    }
}
