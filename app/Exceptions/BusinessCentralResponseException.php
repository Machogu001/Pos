<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class BusinessCentralResponseException extends RuntimeException
{
    public function __construct(public readonly string $bcMessage, string $context)
    {
        parent::__construct($context.': '.$bcMessage);
    }

    public static function messageForUser(Throwable $exception): string
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self && trim($cause->bcMessage) !== '') {
                return $cause->bcMessage;
            }
        }

        return $exception->getMessage();
    }
}
