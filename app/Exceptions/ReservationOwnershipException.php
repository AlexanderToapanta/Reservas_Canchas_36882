<?php

namespace App\Exceptions;

class ReservationOwnershipException extends DomainException
{
    public function __construct(string $message = 'No tienes permiso para acceder o modificar esta reserva.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'RESERVATION_FORBIDDEN';
    }

    public function statusCode(): int
    {
        return 403;
    }
}
