<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;

require_once __DIR__ . '/ProtocolError.php';

final class Packet
{
    public const LIMIT = 1048576;
    public const RECEIVE_MAXIMUM = 8;
    public const TOPIC_ALIAS_LIMIT = 8;
    public const NORMAL_DISCONNECT = "\xe0\x00";
    public const VARIABLE_BYTE_MAX = 268435455;
    public const UNSIGNED_LONG_MAX = 4294967295;
    public const PUBLISH_PROPERTIES = [
        'PayloadFormatIndicator', 'MessageExpiryInterval', 'ContentType', 'ResponseTopic', 'CorrelationData', 'UserProperties'
    ];
    public const AUTHENTICATION_PROPERTIES = ['AuthenticationMethod', 'AuthenticationData'];
    public const USE_ANOTHER_SERVER = 0x9c;
    public const SERVER_MOVED = 0x9d;
    public const CONNACK_PROPERTIES = [
        'SessionExpiryInterval', 'AssignedClientIdentifier', 'ServerKeepAlive', 'AuthenticationMethod', 'AuthenticationData',
        'ResponseInformation', 'ServerReference', 'ReasonString', 'ReceiveMaximum', 'TopicAliasMaximum', 'MaximumQoS',
        'RetainAvailable', 'UserProperties', 'MaximumPacketSize', 'WildcardSubscriptionAvailable',
        'SubscriptionIdentifierAvailable', 'SharedSubscriptionAvailable'
    ];
    private const PROPERTIES = [
        0x01 => ['PayloadFormatIndicator', 'byte'],
        0x02 => ['MessageExpiryInterval', 'long'],
        0x03 => ['ContentType', 'utf8'],
        0x08 => ['ResponseTopic', 'utf8'],
        0x09 => ['CorrelationData', 'binary'],
        0x0b => ['SubscriptionIdentifiers', 'varint'],
        0x11 => ['SessionExpiryInterval', 'long'],
        0x12 => ['AssignedClientIdentifier', 'utf8'],
        0x13 => ['ServerKeepAlive', 'short'],
        0x15 => ['AuthenticationMethod', 'utf8'],
        0x16 => ['AuthenticationData', 'binary'],
        0x17 => ['RequestProblemInformation', 'byte'],
        0x18 => ['WillDelayInterval', 'long'],
        0x19 => ['RequestResponseInformation', 'byte'],
        0x1a => ['ResponseInformation', 'utf8'],
        0x1c => ['ServerReference', 'utf8'],
        0x1f => ['ReasonString', 'utf8'],
        0x21 => ['ReceiveMaximum', 'short'],
        0x22 => ['TopicAliasMaximum', 'short'],
        0x23 => ['TopicAlias', 'short'],
        0x24 => ['MaximumQoS', 'byte'],
        0x25 => ['RetainAvailable', 'byte'],
        0x26 => ['UserProperties', 'pair'],
        0x27 => ['MaximumPacketSize', 'long'],
        0x28 => ['WildcardSubscriptionAvailable', 'byte'],
        0x29 => ['SubscriptionIdentifierAvailable', 'byte'],
        0x2a => ['SharedSubscriptionAvailable', 'byte']
    ];

    private int $offset = 0;

    public function __construct(private readonly string $data)
    {
    }

    public static function frame(int $header, string $body = ''): string
    {
        $packet = chr($header) . self::variable(strlen($body)) . $body;
        if (strlen($packet) > self::LIMIT) {
            throw new RuntimeException('The MQTT packet exceeds the client limit of 1 MiB.');
        }
        return $packet;
    }

    public static function takeFrame(string &$buffer): ?array
    {
        $wire = self::takeFrameBytes($buffer);
        if ($wire === null) {
            return null;
        }
        $cursor = new self($wire);
        $header = $cursor->byte();
        return [$header, new self($cursor->read($cursor->variableNumber()))];
    }

    public static function takeFrameBytes(string &$buffer): ?string
    {
        if (strlen($buffer) < 2) {
            return null;
        }
        $cursor = new self($buffer);
        $cursor->byte();
        $length = $cursor->variableNumber(true);
        if ($length === null) {
            return null;
        }
        $size = $cursor->offset + $length;
        if ($size > self::LIMIT) {
            throw new RuntimeException('The MQTT packet exceeds the client limit of 1 MiB.');
        }
        if (strlen($buffer) < $size) {
            return null;
        }
        $packet = substr($buffer, 0, $size);
        $buffer = substr($buffer, $size);
        return $packet;
    }

    public static function connect(
        string $id,
        string $user,
        #[\SensitiveParameter]
        string $password,
        int $keepAlive,
        int $expiry = 0,
        bool $resume = false,
        #[\SensitiveParameter]
        ?array $will = null,
        int $topicAliasMaximum = 0,
        #[\SensitiveParameter]
        ?array $authentication = null
    ): string {
        if ($topicAliasMaximum < 0 || $topicAliasMaximum > self::TOPIC_ALIAS_LIMIT) {
            throw new RuntimeException('Enter an incoming MQTT topic alias limit between 0 and 8.');
        }
        $flags = ($resume ? 0 : 0x02) | ($user !== '' ? 0x80 : 0) | ($password !== '' ? 0x40 : 0);
        $properties = ['MaximumPacketSize' => self::LIMIT, 'ReceiveMaximum' => self::RECEIVE_MAXIMUM];
        if ($expiry > 0) {
            $properties['SessionExpiryInterval'] = $expiry;
        }
        if ($topicAliasMaximum > 0) {
            $properties['TopicAliasMaximum'] = $topicAliasMaximum;
        }
        if ($authentication !== null) {
            $properties += self::authenticationProperties($authentication['method'], $authentication['data']);
        }
        $willPayload = '';
        if ($will !== null) {
            if (!self::isTopic($will['topic'], false) || !in_array($will['qos'], [0, 1, 2], true)
                || strlen($will['payload']) > 65535 || $will['delay'] < 0 || $will['delay'] > 2147483647) {
                throw new RuntimeException('Check the Last Will topic, message, QoS and delay.');
            }
            $flags |= 4 | ($will['qos'] << 3) | ($will['retain'] ? 32 : 0);
            $willProperties = $will['delay'] === 0 ? [] : ['WillDelayInterval' => $will['delay']];
            $willProperties += $will['properties'] ?? [];
            if (($willProperties['PayloadFormatIndicator'] ?? 0) === 1 && !mb_check_encoding($will['payload'], 'UTF-8')) {
                throw new RuntimeException('The message payload must be valid UTF-8.');
            }
            $willPayload = self::properties($willProperties, ['WillDelayInterval', ...self::PUBLISH_PROPERTIES])
                . self::field($will['topic'], true) . self::field($will['payload'], false);
        }
        return self::frame(0x10, "\x00\x04MQTT\x05" . chr($flags) . pack('n', $keepAlive)
            . self::properties($properties, ['MaximumPacketSize', 'ReceiveMaximum', 'SessionExpiryInterval', 'TopicAliasMaximum', ...self::AUTHENTICATION_PROPERTIES])
            . self::field($id, true) . $willPayload . ($user === '' ? '' : self::field($user, true))
            . ($password === '' ? '' : self::field($password, false)));
    }

    public static function authenticationProperties(string $method, #[\SensitiveParameter] string $data): array
    {
        return ['AuthenticationMethod' => $method, 'AuthenticationData' => base64_encode($data)];
    }

    public static function properties(array $properties, array $allowed): string
    {
        $body = '';
        foreach ($properties as $name => $value) {
            if (!in_array($name, $allowed, true)) {
                throw new RuntimeException('The MQTT property is unavailable for this packet.');
            }
            $id = array_search($name, array_column(self::PROPERTIES, 0), true);
            $id = array_keys(self::PROPERTIES)[$id];
            $type = self::PROPERTIES[$id][1];
            if ($type === 'pair') {
                if (!is_array($value) || !array_is_list($value)) {
                    throw new RuntimeException('Enter MQTT user properties as a list of name and value pairs.');
                }
                foreach ($value as $pair) {
                    if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2) {
                        throw new RuntimeException('Enter MQTT user properties as a list of name and value pairs.');
                    }
                    $body .= chr($id) . self::encodeValue('utf8', $pair[0]) . self::encodeValue('utf8', $pair[1]);
                }
            } else {
                if (($name === 'PayloadFormatIndicator' && !in_array($value, [0, 1], true))
                    || ($name === 'ResponseTopic' && (!is_string($value) || !self::isTopic($value, false)))) {
                    throw new RuntimeException('Enter a valid MQTT property value.');
                }
                $body .= chr($id) . self::encodeValue($type, $value);
            }
        }
        return self::variable(strlen($body)) . $body;
    }

    public function readProperties(array $allowed): array
    {
        $properties = new self($this->read($this->variableNumber()));
        $result = [];
        while (!$properties->empty()) {
            $id = $properties->variableNumber();
            [$name, $type] = self::PROPERTIES[$id] ?? ['', ''];
            if (!in_array($name, $allowed, true) || (isset($result[$name]) && !in_array($type, ['pair', 'varint'], true))) {
                throw new ProtocolError('The broker returned invalid MQTT properties.');
            }
            $value = match ($type) {
                'byte'   => $properties->byte(),
                'short'  => $properties->short(),
                'long'   => unpack('N', $properties->read(4))[1],
                'utf8'   => $properties->readField(true),
                'binary' => $properties->readField(false),
                'varint' => $properties->variableNumber(),
                'pair'   => [$properties->readField(true), $properties->readField(true)]
            };
            if (($type === 'byte' && $value > 1)
                || (in_array($name, ['ReceiveMaximum', 'MaximumPacketSize', 'SubscriptionIdentifiers'], true) && $value === 0)
                || ($name === 'ResponseTopic' && !self::isTopic($value, false))) {
                throw new ProtocolError('The broker returned invalid MQTT properties.');
            }
            if (in_array($type, ['pair', 'varint'], true)) {
                $result[$name][] = $value;
            } else {
                $result[$name] = $value;
            }
        }
        return $result;
    }

    public static function isTopic(string $value, bool $filter): bool
    {
        if ($value === '' || !self::isUtf8($value) || strlen($value) > 65535) {
            return false;
        }
        if (!$filter) {
            return strpbrk($value, '+#') === false;
        }
        if (str_starts_with($value, '$share/')) {
            $parts = explode('/', $value, 3);
            if (count($parts) !== 3 || $parts[1] === '' || strpbrk($parts[1], '+#') !== false || $parts[2] === '') {
                return false;
            }
            $value = $parts[2];
        }
        $levels = explode('/', $value);
        foreach ($levels as $index => $level) {
            if ((str_contains($level, '+') && $level !== '+')
                || (str_contains($level, '#') && ($level !== '#' || $index !== count($levels) - 1))) {
                return false;
            }
        }
        return true;
    }

    public static function matchesTopicFilter(string $topic, string $filter): bool
    {
        if (str_starts_with($filter, '$share/') || !self::isTopic($filter, true)) {
            return false;
        }
        return self::matchesValidatedFilter($topic, $filter);
    }

    /** Der Aufrufer hat den Filter bereits geprüft und bei einem Shared-Abo den Gruppennamen entfernt. */
    public static function matchesValidatedFilter(string $topic, string $filter): bool
    {
        if (str_starts_with($topic, '$') && ($filter[0] === '+' || $filter[0] === '#')) {
            return false;
        }
        $levels = explode('/', $topic);
        foreach (explode('/', $filter) as $index => $level) {
            if ($level === '#') {
                return true;
            }
            if (!isset($levels[$index]) || ($level !== '+' && $level !== $levels[$index])) {
                return false;
            }
        }
        return count($levels) === $index + 1;
    }

    public static function field(string $value, bool $utf8): string
    {
        $length = strlen($value);
        if ($length > 65535 || ($utf8 && !self::isUtf8($value))) {
            throw new RuntimeException('Enter a valid MQTT string of at most 65535 bytes.');
        }
        return pack('n', $length) . $value;
    }

    public function readField(bool $utf8): string
    {
        $value = $this->read($this->short());
        if ($utf8 && !self::isUtf8($value)) {
            throw new ProtocolError('The broker sent an invalid MQTT string.', 0x81);
        }
        return $value;
    }

    public function short(): int
    {
        return unpack('n', $this->read(2))[1];
    }

    public function byte(): int
    {
        return ord($this->read(1));
    }

    public function empty(): bool
    {
        return $this->offset === strlen($this->data);
    }

    public function rest(): string
    {
        return $this->read(strlen($this->data) - $this->offset);
    }

    private static function isUtf8(string $value): bool
    {
        return !str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8');
    }

    private static function encodeValue(string $type, mixed $value): string
    {
        return match (true) {
            $type === 'byte' && is_int($value) && $value >= 0 && $value <= 255                      => chr($value),
            $type === 'long' && self::isUnsignedLong($value)                                        => pack('nn', (int) ($value / 65536), (int) fmod($value, 65536)),
            $type === 'short' && is_int($value) && $value >= 0 && $value <= 65535                   => pack('n', $value),
            $type === 'varint' && is_int($value) && $value > 0 && $value <= self::VARIABLE_BYTE_MAX => self::variable($value),
            $type === 'utf8' && is_string($value)                                                   => self::field($value, true),
            $type === 'binary' && is_string($value) && base64_decode($value, true) !== false        => self::field(base64_decode($value, true), false),
            default                                                                                 => throw new RuntimeException('Enter a valid MQTT property value.')
        };
    }

    private static function isUnsignedLong(mixed $value): bool
    {
        return (is_int($value) || (PHP_INT_SIZE === 4 && is_float($value) && $value > PHP_INT_MAX && floor($value) === $value))
            && $value >= 0 && $value <= self::UNSIGNED_LONG_MAX;
    }

    private static function variable(int $number): string
    {
        if ($number < 0 || $number > self::VARIABLE_BYTE_MAX) {
            throw new RuntimeException('The MQTT packet is too large.');
        }
        $encoded = '';
        do {
            $byte = $number & 0x7f;
            $number >>= 7;
            $encoded .= chr($number > 0 ? ($byte | 0x80) : $byte);
        } while ($number > 0);
        return $encoded;
    }

    private function variableNumber(bool $allowPartial = false): ?int
    {
        $value = 0;
        for ($shift = 0; $shift < 28; $shift += 7) {
            if ($allowPartial && $this->empty()) {
                return null;
            }
            $byte = $this->byte();
            $value |= ($byte & 0x7f) << $shift;
            if ($byte < 128 && ($shift === 0 || $byte > 0)) {
                return $value;
            }
            if ($byte < 128) {
                break;
            }
        }
        throw new ProtocolError('The broker sent an invalid MQTT length.', 0x81);
    }

    private function read(int $length): string
    {
        if ($length > strlen($this->data) - $this->offset) {
            throw new ProtocolError('The broker sent an incomplete MQTT packet.', 0x81);
        }
        $value = substr($this->data, $this->offset, $length);
        $this->offset += $length;
        return $value;
    }
}
