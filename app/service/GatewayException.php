<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;

final class GatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }
}
