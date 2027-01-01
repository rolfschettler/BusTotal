<?php

namespace App\Services\Mail;

use RuntimeException;

/** Eine Mail ging nicht hinaus (oder es ist unklar). Die Meldung ist für den Benutzer geschrieben: Grund und Lösung. */
class MailException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $unclear = false)
    {
        parent::__construct($message);
    }
}
