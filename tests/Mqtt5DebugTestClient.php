<?php

declare(strict_types=1);

final class Mqtt5DebugTestClient extends MQTT5Client
{
    public bool $failDebug = false;

    protected function getTime(): int
    {
        return time();
    }

    protected function SendDebug(string $Message, string $Data, int $Format): bool
    {
        if ($this->failDebug) {
            throw new RuntimeException('Debug channel unavailable.');
        }
        return parent::SendDebug($Message, $Data, $Format);
    }
}
