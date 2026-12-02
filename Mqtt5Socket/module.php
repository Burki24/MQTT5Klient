<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\DataFlow;
use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Transport;
use Burki24\MosquittoBroker\Mqtt5\TransportRequirement;
use Burki24\SymconModuleHelper\DebugFlowHelper;

require_once __DIR__ . '/../libs/Mqtt5DataFlow.php';
require_once __DIR__ . '/../Mqtt5Client/Packet.php';
require_once __DIR__ . '/Transport.php';
if (!trait_exists(DebugFlowHelper::class, false)) {
    require_once __DIR__ . '/../libs/helper/DebugFlowHelper.php';
}

class MQTT5Socket extends IPSModuleStrict
{
    use DebugFlowHelper;

    private const RETRY_SECONDS = 5;
    private const CONNECT_INTERVAL = 1000;
    private const EXCHANGE_INTERVAL = 200;
    private const QUEUE_PART_BYTES = DataFlow::SEND_LIMIT;
    private const QUEUE_LIMIT_BYTES = 2 * self::QUEUE_PART_BYTES;
    private const INVALID_ENDPOINT = 201;
    private const START_FAILED = 208;

    public function Create(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, function (): void
        {
            parent::Create();
            $this->RegisterPropertyBoolean('Enabled', false);
            $this->RegisterPropertyString('Host', '');
            $this->RegisterPropertyInteger('Port', 1883);
            $this->RegisterPropertyBoolean('UseTLS', false);
            $this->RegisterPropertyBoolean('VerifyPeer', true);
            $this->RegisterPropertyBoolean('VerifyHost', true);
            $this->RegisterPropertyString('CAFile', '');
            $this->RegisterPropertyString('CertificateFile', '');
            $this->RegisterPropertyString('KeyFile', '');
            $this->RegisterPropertyString('KeyPassword', '');
            $this->RegisterTimer('TransportTick', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'TransportTick\', 0);');
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            $this->RegisterMessage(0, IPS_KERNELSHUTDOWN);
        }, true);
    }

    public function Destroy(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, function (): void
        {
            $this->SetBuffer('Revision', '');
            $this->withWorker(fn () => $this->disconnect(), 5000);
            parent::Destroy();
        }, true);
    }

    public function ApplyChanges(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->applyConfiguration(), true);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, function () use ($TimeStamp, $SenderID, $Message, $Data): void
        {
            parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
            if ($Message === IPS_KERNELSTARTED) {
                $this->ApplyChanges();
            } elseif ($Message === IPS_KERNELSHUTDOWN) {
                $this->SetTimerInterval('TransportTick', 0);
                $this->withWorker(fn () => $this->disconnect($this->mayDisconnectGracefully() ? Packet::NORMAL_DISCONNECT : ''), 5000);
            }
        }, true, ['SymconMeldung' => $Message]);
    }

    public function RequestAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        if ($Ident === 'TransportTick') {
            $this->withWorker(fn () => $this->transportTick(), 1);
        }
    }

    public function ForwardData(#[SensitiveParameter] string $JSONString): string
    {
        $function = __FUNCTION__;
        return $this->DebugFlowCall($function, __LINE__, function () use ($JSONString, $function): string
        {
            if (strlen($JSONString) > 2 * Packet::LIMIT + 1024) {
                return '';
            }
            $data = json_decode($JSONString, true);
            if (($data['DataID'] ?? null) !== DataFlow::TX || !is_string($data['Token'] ?? null) || !is_string($data['Buffer'] ?? null)) {
                return '';
            }
            return $this->locked(function () use ($data, $function): string
            {
                $token = $this->GetBuffer('Connection');
                if ($token === '' || $token !== $data['Token']) {
                    return '';
                }
                $queue = $this->GetBuffer('QueueFirst') . $this->GetBuffer('QueueSecond');
                $wire = $data['Buffer'];
                if ($wire === '' || !ctype_xdigit($wire) || strlen($wire) % 2 !== 0 || strlen($queue) + strlen($wire) > self::QUEUE_LIMIT_BYTES) {
                    $this->DebugFlowEvent($function, __LINE__, 'FEHLER', 'Paket abgelehnt. Die Daten sind ungültig oder der Sendepuffer ist voll.');
                    return '';
                }
                $queue .= $wire;
                $this->SetBuffer('QueueFirst', substr($queue, 0, self::QUEUE_PART_BYTES));
                $this->SetBuffer('QueueSecond', substr($queue, self::QUEUE_PART_BYTES));
                $this->DebugFlowEvent($function, __LINE__, 'EMPFANG', 'Paket zur Übertragung angenommen.', ['PaketBytes' => intdiv(strlen($wire), 2)]);
                return '1';
            });
        }, false, ['Schnittstelle' => 'MQTT 5 Client']);
    }

    private function applyConfiguration(): void
    {
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->SetBuffer('Revision', '');
        $this->withWorker(function (): void
        {
            $this->SetTimerInterval('TransportTick', 0);
            $this->disconnect($this->mayDisconnectGracefully() ? Packet::NORMAL_DISCONNECT : '');
            $this->SetStatus(IS_INACTIVE);
            $this->SetBuffer('RetryAfter', '0');
            $this->notify('Close');
            try {
                Transport::checkRequirements();
                if (!$this->ReadPropertyBoolean('Enabled')) {
                    return;
                }
                $this->endpoint();
            } catch (RuntimeException $error) {
                $this->reportConfigurationError($error);
                return;
            }
            $this->SetTimerInterval('TransportTick', self::CONNECT_INTERVAL);
        }, 5000);
    }

    private function endpoint(): array
    {
        $host = trim($this->ReadPropertyString('Host'));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        $port = $this->ReadPropertyInteger('Port');
        $ipv6 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if ((!$ipv6 && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Check the MQTT broker host and port.');
        }
        $address = ($ipv6 ? '[' . $host . ']' : $host) . ':' . $port;
        if (!$this->ReadPropertyBoolean('UseTLS')) {
            return [$address, null];
        }
        $tls = ['Host' => $host, 'VerifyPeer' => $this->ReadPropertyBoolean('VerifyPeer'), 'VerifyHost' => $this->ReadPropertyBoolean('VerifyHost')];
        foreach (['CAFile', 'CertificateFile', 'KeyFile'] as $property) {
            $file = trim($this->ReadPropertyString($property));
            if ($file !== '') {
                if (!preg_match('~^(?:/|[A-Z]:[/\\\\])~i', $file) || !is_file($file) || !is_readable($file)) {
                    throw new RuntimeException('Check the local MQTT TLS certificate and key files.');
                }
                $tls[$property] = $file;
            }
        }
        if (isset($tls['KeyFile']) && !isset($tls['CertificateFile'])) {
            throw new RuntimeException('Check the local MQTT TLS certificate and key files.');
        }
        if (isset($tls['CertificateFile']) && (!function_exists('openssl_pkey_get_private') || !function_exists('openssl_pkey_export'))) {
            throw new TransportRequirement('MQTT TLS client certificates require the PHP OpenSSL key functions.', TransportRequirement::OPENSSL);
        }
        return [$address, $tls];
    }

    private function transportTick(): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY || !$this->ReadPropertyBoolean('Enabled')) {
            return;
        }
        $worker = $this->worker();
        $token = $this->GetBuffer('Connection');
        try {
            if ($worker === null) {
                if (time() >= (int) $this->GetBuffer('RetryAfter') && ($this->notify('Probe')['Ready'] ?? false) === true) {
                    $this->startWorker();
                }
                return;
            }
            if ($token !== '') {
                if (time() !== (int) $this->GetBuffer('LastTick')) {
                    $this->SetBuffer('LastTick', (string) time());
                    $reply = $this->notify('Tick', $token);
                    if (!$this->handleReply($worker, $reply)) {
                        $this->retry($token, reply: $reply);
                        return;
                    }
                }
                $outbound = $this->locked(function (): string
                {
                    $bytes = $this->GetBuffer('QueueFirst') . $this->GetBuffer('QueueSecond');
                    $this->SetBuffer('QueueFirst', '');
                    $this->SetBuffer('QueueSecond', '');
                    return hex2bin($bytes);
                });
                $this->send($worker, $outbound);
            }
            $deadline = hrtime(true) + 60_000_000;
            do {
                [$status, $wire] = Transport::request($worker, '/poll');
                if ($status === 202) {
                    return;
                }
                if ($status !== 200 && $status !== 204) {
                    $reason = match ($wire) {
                        'packet-size'     => 0x95,
                        'packet-length'   => 0x81,
                        'receive-maximum' => 0x93,
                        default           => null
                    };
                    if ($token !== '' && $reason !== null) {
                        $reply = $this->notify('FrameError', $token, ['Reason' => $reason]);
                        $this->retry($token, reply: $reply);
                        return;
                    }
                    throw new RuntimeException(match ($wire) {
                        'tcp-open'      => 'The TCP connection to the MQTT broker could not be opened.',
                        'tls-open'      => 'The TLS connection to the MQTT broker could not be established.',
                        'tcp-closed'    => 'The TCP connection to the MQTT broker was closed.',
                        'packet-size'   => 'The MQTT packet exceeds the client limit of 1 MiB.',
                        'packet-length' => 'The broker sent an invalid MQTT length.',
                        default         => 'The local MQTT transport process stopped responding.'
                    });
                }
                if ($token === '') {
                    $token = bin2hex(random_bytes(16));
                    $this->locked(fn () => $this->SetBuffer('Connection', $token));
                    $this->SetBuffer('LastTick', (string) time());
                    $this->SetStatus(IS_ACTIVE);
                    $this->SetTimerInterval('TransportTick', self::EXCHANGE_INTERVAL);
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'Transportverbindung aufgebaut.');
                    if (!$this->handleReply($worker, $this->notify('Open', $token, ['Socket' => $this->InstanceID]))) {
                        $this->retry($token);
                        return;
                    }
                }
                if ($status === 204) {
                    return;
                }
                $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'Vollständiges MQTT-Paket an den Splitter übergeben.', ['PaketBytes' => strlen($wire)]);
                $reply = $this->notify('Frame', $token, ['Buffer' => bin2hex($wire)]);
                if (!$this->handleReply($worker, $reply, $token)) {
                    $this->retry($token, reply: $reply);
                    return;
                }
            } while (hrtime(true) < $deadline);
        } catch (TransportRequirement $error) {
            $this->reportConfigurationError($error);
        } catch (RuntimeException $error) {
            $this->DebugFlowException(__FUNCTION__, __LINE__, $error);
            $this->retry($token, $error->getMessage(), $worker === null ? self::START_FAILED : IS_INACTIVE);
        }
    }

    private function startWorker(): void
    {
        [$address, $tls] = $this->endpoint();
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'Verbindung zum MQTT-Broker wird geöffnet.', ['Transport' => $tls === null ? 'TCP' : 'TLS']);
        if (isset($tls['CertificateFile'])) {
            $tls['Certificate'] = @file_get_contents($tls['CertificateFile'], false, null, 0, 128 * 1024);
            $keyFile = $tls['KeyFile'] ?? $tls['CertificateFile'];
            $key = @openssl_pkey_get_private('file://' . $keyFile, $this->ReadPropertyString('KeyPassword'));
            // Exporting an existing key as PEM does not need a system OpenSSL configuration.
            $options = ['config' => PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'];
            if ($tls['Certificate'] === false || $key === false || !@openssl_pkey_export($key, $privateKey, null, $options)) {
                throw new RuntimeException('Check the local MQTT TLS certificate and key files.');
            }
            $tls['Key'] = $privateKey;
            unset($tls['CertificateFile'], $tls['KeyFile']);
        }
        $this->SetBuffer('Worker', json_encode(Transport::start($address, $tls, IPS_GetKernelDir()), JSON_THROW_ON_ERROR));
    }

    private function handleReply(#[SensitiveParameter] array $worker, #[SensitiveParameter] array $reply, string $token = ''): bool
    {
        if ($reply === [] || ($reply['Close'] ?? false)) {
            return false;
        }
        if (is_int($reply['Hold'] ?? null)) {
            [$status] = Transport::request($worker, '/hold?id=' . $reply['Hold']);
            if ($status !== 204) {
                throw new RuntimeException('The local MQTT transport process stopped responding.');
            }
        }
        if (is_int($reply['Release'] ?? null)) {
            $deliver = ($reply['Deliver'] ?? false) ? '1' : '0';
            [$status, $wire] = Transport::request($worker, '/release?id=' . $reply['Release'] . '&deliver=' . $deliver);
            if ($status === 200) {
                $this->notify('Deliver', $token, ['Buffer' => bin2hex($wire)]);
            } elseif ($status !== 204) {
                throw new RuntimeException('The local MQTT transport process stopped responding.');
            }
        }
        $wire = $reply['Buffer'] ?? '';
        if (is_string($wire) && ctype_xdigit($wire) && strlen($wire) % 2 === 0 && strlen($wire) <= 2 * Packet::LIMIT) {
            $this->send($worker, hex2bin($wire));
        }
        return true;
    }

    private function send(#[SensitiveParameter] array $worker, #[SensitiveParameter] string $wire): void
    {
        if ($wire !== '' && Transport::request($worker, '/send', $wire)[0] !== 204) {
            throw new RuntimeException('The local MQTT transport process could not forward the packet.');
        }
    }

    private function retry(string $token, ?string $error = null, int $status = IS_INACTIVE, array $reply = []): void
    {
        $wire = $reply['DisconnectPacket'] ?? '';
        $packet = is_string($wire) && preg_match('/\Ae001[89a-f][0-9a-f]\z/', $wire) === 1
            ? hex2bin($wire) : (($reply['Graceful'] ?? false) === true ? Packet::NORMAL_DISCONNECT : '');
        $this->disconnect($packet);
        $this->SetStatus($status);
        $this->SetBuffer('RetryAfter', (string) (time() + self::RETRY_SECONDS));
        $this->SetTimerInterval('TransportTick', self::CONNECT_INTERVAL);
        $this->notify($error === null ? 'Close' : 'Error', $token, ['Error' => $error]);
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Der Transport versucht es nach der Wartezeit erneut.', ['VerzögerungSekunden' => self::RETRY_SECONDS]);
    }

    private function reportConfigurationError(RuntimeException $error): void
    {
        $this->SetTimerInterval('TransportTick', 0);
        $status = $error instanceof TransportRequirement ? $error->getCode() : self::INVALID_ENDPOINT;
        $this->SetStatus($status);
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'FEHLER', 'Der Transporttimer wurde wegen fehlender Voraussetzungen oder ungültiger Einstellungen angehalten.', ['Status' => $status]);
        $this->notify('Error', '', ['Error' => $error->getMessage()]);
    }

    private function worker(): ?array
    {
        return json_decode($this->GetBuffer('Worker'), true);
    }

    private function mayDisconnectGracefully(): bool
    {
        $token = $this->GetBuffer('Connection');
        return $token !== '' && ($this->notify('Disconnect', $token)['Graceful'] ?? false) === true;
    }

    private function disconnect(string $packet = ''): void
    {
        $worker = $this->worker();
        $this->SetBuffer('Worker', '');
        $this->locked(fn () => $this->clearQueue());
        if ($worker !== null) {
            try {
                Transport::request($worker, '/stop', $packet);
            } catch (RuntimeException) {
                // A former worker exits automatically when its control socket is no longer polled.
            }
        }
    }

    private function notify(string $event, string $token = '', array $data = []): array
    {
        $responses = $this->SendDataToChildren(json_encode(['DataID' => DataFlow::RX, 'Event' => $event, 'Token' => $token, ...$data], JSON_THROW_ON_ERROR));
        $result = [];
        foreach ($responses as $response) {
            $value = is_string($response) ? json_decode($response, true) : null;
            if (!is_array($value) || $value === []) {
                continue;
            }
            if ($result !== []) {
                return [];
            }
            $result = $value;
        }
        return $result;
    }

    private function clearQueue(): void
    {
        $this->SetBuffer('Connection', '');
        $this->SetBuffer('QueueFirst', '');
        $this->SetBuffer('QueueSecond', '');
    }

    private function withWorker(callable $operation, int $timeout): void
    {
        $worker = 'Mqtt5Socket.Transport.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($worker, $timeout)) {
            if ($timeout === 1) {
                return;
            }
            throw new RuntimeException($this->Translate('Another MQTT client operation is in progress.'));
        }
        try {
            $operation();
        } finally {
            IPS_SemaphoreLeave($worker);
        }
    }

    private function locked(callable $operation): mixed
    {
        $lock = 'Mqtt5Socket.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            throw new RuntimeException('Another MQTT client operation is in progress.');
        }
        try {
            return $operation();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }
}
