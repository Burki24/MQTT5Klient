<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;

final class ProtocolError extends RuntimeException
{
    public function __construct(string $message, int $reason = 0x82)
    {
        parent::__construct($message, $reason);
    }
}
