<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

final class BrokerEndpoint
{
    public static function fromHost(string $host, int $port): ?array
    {
        if ($port < 1 || $port > 65535) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = inet_ntop(inet_pton($host));
            return ['Host' => $host, 'Port' => $port, 'Address' => '[' . $host . ']:' . $port];
        }
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }
        $host = strtolower($host);
        return ['Host' => $host, 'Port' => $port, 'Address' => $host . ':' . $port];
    }

    public static function fromReference(string $reference, int $defaultPort): ?array
    {
        if (filter_var($reference, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::fromHost($reference, $defaultPort);
        }
        if (preg_match('/\A(?:\[([0-9a-f:.]+)\]|([a-z0-9.-]+))(?::([0-9]{1,5}))?\z/i', $reference, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $ipv6 = $parts[1];
        if ($ipv6 !== null && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
        return self::fromHost($ipv6 ?? $parts[2], isset($parts[3]) ? (int) $parts[3] : $defaultPort);
    }
}
