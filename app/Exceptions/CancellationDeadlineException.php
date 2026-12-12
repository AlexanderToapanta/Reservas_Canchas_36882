<?php

namespace App\Exceptions;

class CancellationDeadlineException extends DomainException
{
    public function __construct(string $message = 'El plazo mínimo para cancelar esta reserva ha vencido.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'CANCELLATION_DEADLINE_PASSED';
    }

    public function statusCode(): int
    {
        return 422;
    }
}
