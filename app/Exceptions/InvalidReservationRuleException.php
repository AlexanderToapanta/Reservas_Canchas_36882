<?php

namespace App\Exceptions;

class InvalidReservationRuleException extends DomainException
{
    public function __construct(string $message = 'La solicitud incumple una regla de reserva.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'INVALID_RESERVATION_RULE';
    }

    public function statusCode(): int
    {
        return 422;
    }
}
