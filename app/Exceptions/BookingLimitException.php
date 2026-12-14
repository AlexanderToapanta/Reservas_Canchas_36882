<?php

namespace App\Exceptions;

class BookingLimitException extends DomainException
{
    public function __construct(
        string $message = 'Has alcanzado el límite máximo de reservas futuras activas.',
        private string $codeName = 'BOOKING_LIMIT_EXCEEDED',
        private int $httpStatus = 422
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->codeName;
    }

    public function statusCode(): int
    {
        return $this->httpStatus;
    }
}
