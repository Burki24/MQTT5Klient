<?php

declare(strict_types=1);

final class Mqtt5DebugTestClient extends MQTT5Client
{
    public bool $failDebug = false;
    public bool $acceptPublication = true;
    public array $outbound = [];
    public array $notifications = [];

    protected function SendDataToParent(string $Data): string
    {
        if (!$this->acceptPublication) {
            return '';
        }
        $this->outbound[] = json_decode($Data, true, flags: JSON_THROW_ON_ERROR);
        return '1';
    }

    protected function SendDataToChildren(string $Data): array
    {
        $this->notifications[] = json_decode($Data, true, flags: JSON_THROW_ON_ERROR);
        return [];
    }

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
