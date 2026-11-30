<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;
use SensitiveParameter;

final class Transport
{
    private const CONNECT_TIMEOUT = 5;
    private const CHUNK = 65536;

    /** @return resource */
    public static function open(string $address, #[SensitiveParameter] ?array $tls)
    {
        $context = stream_context_create($tls === null ? [] : ['ssl' => $tls]);
        $stream = @stream_socket_client($address, $number, $error, self::CONNECT_TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            throw new RuntimeException('The TCP connection to the MQTT broker could not be opened.');
        }
        try {
            stream_set_timeout($stream, self::CONNECT_TIMEOUT);
            if ($tls !== null && @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('The TLS connection to the MQTT broker could not be established.');
            }
            if (!stream_set_blocking($stream, false)) {
                throw new RuntimeException('The MQTT transport could not be started.');
            }
        } catch (RuntimeException $error) {
            fclose($stream);
            throw $error;
        }
        return $stream;
    }

    /** @param resource $stream */
    public static function exchange($stream, #[SensitiveParameter] string &$outbound): string
    {
        $read = [$stream];
        $write = $outbound === '' ? [] : [$stream];
        $except = null;
        if (@stream_select($read, $write, $except, 0, 200000) === false) {
            throw new RuntimeException('The TCP connection to the MQTT broker was closed.');
        }
        if ($write !== []) {
            $written = @fwrite($stream, substr($outbound, 0, self::CHUNK));
            if ($written === false) {
                throw new RuntimeException('The TCP connection to the MQTT broker was closed.');
            }
            $outbound = substr($outbound, $written);
        }
        if ($read === []) {
            return '';
        }
        $data = @fread($stream, self::CHUNK);
        if ($data === false || ($data === '' && feof($stream))) {
            throw new RuntimeException('The TCP connection to the MQTT broker was closed.');
        }
        return $data;
    }
}
