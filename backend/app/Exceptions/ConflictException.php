<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Eine Änderung ist im aktuellen Zustand nicht erlaubt (HTTP 409), z. B. Zurückspielen einer Sicherung,
 * die neuer als das Programm ist. Die Meldung erscheint so im Frontend, sie sagt also,
 * was los ist und was zu tun ist.
 */
class ConflictException extends HttpException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(409, $message, $previous);
    }
}
