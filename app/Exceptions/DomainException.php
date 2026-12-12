<?php

namespace App\Exceptions;

use RuntimeException;

abstract class DomainException extends RuntimeException
{
    abstract public function errorCode(): string;

    abstract public function statusCode(): int;
}
