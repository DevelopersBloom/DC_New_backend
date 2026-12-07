<?php

namespace App\Exceptions;

/**
 * A re-provide deal that cannot be reversed exactly (Q15), so it is refused
 * (422) instead of being reversed half-way.
 */
class ReprovideReversalException extends \RuntimeException
{
    public string $errorCode;

    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }
}
