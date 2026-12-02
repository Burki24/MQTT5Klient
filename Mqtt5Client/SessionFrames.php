<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;
use SensitiveParameter;

final class SessionFrames
{
    private readonly string $directory;

    public function __construct(string $kernelDirectory, int $instance)
    {
        $this->directory = rtrim($kernelDirectory, '/\\') . '/cache/Mqtt5Client/' . $instance;
    }

    public function prepare(): void
    {
        if ((!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) || !is_writable($this->directory)) {
            throw new RuntimeException('The MQTT session cache could not be written.');
        }
    }

    public function store(string $key, #[SensitiveParameter] string $frame): void
    {
        $path = $this->directory . '/' . $key;
        if (@file_put_contents($path, $frame) !== strlen($frame)) {
            $this->forget($key);
            throw new RuntimeException('The MQTT session cache could not be written.');
        }
    }

    public function read(string $key, int $limit = Packet::LIMIT): string
    {
        $frame = @file_get_contents($this->directory . '/' . $key, false, null, 0, $limit + 1);
        return $frame === false || strlen($frame) > $limit ? '' : $frame;
    }

    public function forget(string $key): void
    {
        $path = $this->directory . '/' . $key;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function clear(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (@scandir($this->directory) ?: [] as $name) {
            if (preg_match('/^(Sent|Received|Resolved)[1-9][0-9]{0,4}$/D', $name)) {
                $this->forget($name);
            }
        }
        @rmdir($this->directory);
    }
}
