<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\BrokerEndpoint;
use Burki24\MosquittoBroker\Mqtt5\DataFlow;
use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Transport;
use Burki24\MosquittoBroker\Mqtt5\TransportRequirement;
use Burki24\SymconModuleHelper\DebugFlowHelper;

require_once __DIR__ . '/../libs/Mqtt5DataFlow.php';
require_once __DIR__ . '/../Mqtt5Client/Packet.php';
require_once __DIR__ . '/BrokerEndpoint.php';
require_once __DIR__ . '/Transport.php';
if (!trait_exists(DebugFlowHelper::class, false)) {
    require_once __DIR__ . '/../libs/helper/DebugFlowHelper.php';
}

class MQTT5Socket extends IPSModuleStrict
{
    use DebugFlowHelper;

    private const RETRY_SECONDS = 5;
    private const MAX_REDIRECTIONS = 5;
    private const CONNECT_INTERVAL = 1000;
    private const EXCHANGE_INTERVAL = 200;
    private const BACKLOG_INTERVAL = 25;
    private const IDLE_INTERVAL = 500;
    private const RECEIVE_BUDGET_NS = 60_000_000;
    private const SESSION_TICK_SECONDS = 0.5;
    private const BUSY_PACKET_COUNT = 8;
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
            $this->RegisterPropertyBoolean('FollowServerReference', false);
            $this->RegisterPropertyBoolean('UseWebSocket', false);
            $this->RegisterPropertyString('WebSocketPath', '/mqtt');
            $this->RegisterPropertyBoolean('UseTLS', false);
            $this->RegisterPropertyBoolean('VerifyPeer', true);
            $this->RegisterPropertyBoolean('VerifyHost', true);
            $this->RegisterPropertyString('CAFile', '');
            $this->RegisterPropertyString('CertificateFile', '');
            $this->RegisterPropertyString('KeyFile', '');
            $this->RegisterPropertyString('KeyPassword', '');
            $this->RegisterAttributeString('PermanentBroker', '');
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
                $this->withWorker(function (): void
                {
                    $this->SetTimerInterval('TransportTick', 0);
                    $this->disconnect($this->mayDisconnectGracefully() ? Packet::NORMAL_DISCONNECT : '');
                }, 5000);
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
            $this->SetBuffer('RedirectRoute', '');
            $this->SetBuffer('RetryAfter', '0');
            $this->notify('Close');
            if (!$this->ReadPropertyBoolean('FollowServerReference') && $this->ReadAttributeString('PermanentBroker') !== '') {
                $this->WriteAttributeString('PermanentBroker', '');
            }
            try {
                Transport::checkRequirements();
                if (!$this->ReadPropertyBoolean('Enabled')) {
                    return;
                }
                $broker = $this->configuredBroker();
                $this->webSocketPath();
                $this->tlsSettings($broker['Host']);
                if ($this->ReadAttributeString('PermanentBroker') !== '' && $this->permanentBroker($broker) === null) {
                    $this->WriteAttributeString('PermanentBroker', '');
                }
            } catch (RuntimeException $error) {
                $this->reportConfigurationError($error);
                return;
            }
            $this->SetTimerInterval('TransportTick', self::CONNECT_INTERVAL);
        }, 5000);
    }

    private function configuredBroker(): array
    {
        $host = trim($this->ReadPropertyString('Host'));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        return BrokerEndpoint::fromHost($host, $this->ReadPropertyInteger('Port'))
            ?? throw new RuntimeException('Check the MQTT broker host and port.');
    }

    private function tlsSettings(string $host): ?array
    {
        if (!$this->ReadPropertyBoolean('UseTLS')) {
            return null;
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
        return $tls;
    }

    private function webSocketPath(): string
    {
        if (!$this->ReadPropertyBoolean('UseWebSocket')) {
            return '';
        }
        $path = $this->ReadPropertyString('WebSocketPath');
        if (strlen($path) > 2048 || preg_match('~\A/(?!/)[\x21-\x7e]*\z~', $path) !== 1
            || strpbrk($path, '#\\') !== false || preg_match('/%(?![0-9a-f]{2})/i', $path) === 1) {
            throw new RuntimeException('Enter a WebSocket path starting with a slash, such as /mqtt.');
        }
        return $path;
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
                $now = hrtime(true) / 1e9;
                if ($this->GetBuffer('FastKeepAlive') === '1' || $now - (float) $this->GetBuffer('LastSessionTick') >= self::SESSION_TICK_SECONDS) {
                    $this->SetBuffer('LastSessionTick', (string) $now);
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
            $deadline = hrtime(true) + self::RECEIVE_BUDGET_NS;
            $packets = 0;
            $pollPath = $this->GetBuffer('LegacyPoll') === '1' ? '/poll' : '/poll-batch';
            do {
                [$status, $wire] = Transport::request($worker, $pollPath);
                if ($status === 404 && $pollPath === '/poll-batch') {
                    $this->SetBuffer('LegacyPoll', '1');
                    $pollPath = '/poll';
                    [$status, $wire] = Transport::request($worker, $pollPath);
                }
                if ($status === 202) {
                    return;
                }
                if ($status !== 200 && $status !== 204 && $status !== 206) {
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
                        'websocket-open'=> 'The MQTT broker did not accept the WebSocket upgrade with the mqtt subprotocol.',
                        'tcp-closed'    => 'The TCP connection to the MQTT broker was closed.',
                        'packet-size'   => 'The MQTT packet exceeds the client limit of 1 MiB.',
                        'packet-length' => 'The broker sent an invalid MQTT length.',
                        default         => 'The local MQTT transport process stopped responding.'
                    });
                }
                if ($token === '') {
                    $token = bin2hex(random_bytes(16));
                    $this->locked(fn () => $this->SetBuffer('Connection', $token));
                    $this->SetBuffer('LastSessionTick', (string) (hrtime(true) / 1e9));
                    $this->SetStatus(IS_ACTIVE);
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'Transportverbindung aufgebaut.');
                    if (!$this->handleReply($worker, $this->notify('Open', $token, ['Socket' => $this->InstanceID, 'Endpoint' => $worker['Endpoint'] ?? '']))) {
                        $this->retry($token);
                        return;
                    }
                }
                if ($status === 204) {
                    break;
                }
                $frames = $status === 206 ? $this->publicationFrames($wire) : [$wire];
                $packets += count($frames);
                if ($status === 206 && count($frames) > 1 && $this->GetBuffer('FrameBatch') === '1') {
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'QoS-0-Pakete gesammelt an den Splitter übergeben.', [
                        'Pakete' => count($frames), 'PaketBytes' => strlen($wire)
                    ]);
                    $reply = $this->notify('FrameBatch', $token, ['Buffers' => array_map('bin2hex', $frames)]);
                    $processed = $reply['Processed'] ?? null;
                    if (!is_int($processed) || $processed < 1 || $processed > count($frames) || !$this->handleReply($worker, $reply, $token)) {
                        $this->retry($token, reply: $reply);
                        return;
                    }
                    // Send any pending MQTT response before falling back to individual delivery of the remainder.
                    $frames = array_slice($frames, $processed);
                }
                foreach ($frames as $packet) {
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'Vollständiges MQTT-Paket an den Splitter übergeben.', ['PaketBytes' => strlen($packet)]);
                    $reply = $this->notify('Frame', $token, ['Buffer' => bin2hex($packet)]);
                    if (!$this->handleReply($worker, $reply, $token)) {
                        $this->retry($token, reply: $reply);
                        return;
                    }
                }
            } while (hrtime(true) < $deadline);
            if ($status !== 204) {
                // Das Zeitbudget war vor einer Leermeldung erreicht. Der nächste Timer prüft den Puffer erneut.
                $interval = self::BACKLOG_INTERVAL;
                $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Empfangsbudget erreicht. Der Empfangspuffer wird früher erneut geprüft.', [
                    'Pakete' => $packets, 'TimerIntervallMillisekunden' => $interval
                ]);
            } else {
                $interval = $this->GetBuffer('FastKeepAlive') === '1' || $packets >= self::BUSY_PACKET_COUNT
                    ? self::EXCHANGE_INTERVAL : self::IDLE_INTERVAL;
            }
            if ($this->GetTimerInterval('TransportTick') !== $interval) {
                $this->SetTimerInterval('TransportTick', $interval);
            }
        } catch (TransportRequirement $error) {
            $this->reportConfigurationError($error);
        } catch (RuntimeException $error) {
            $this->DebugFlowException(__FUNCTION__, __LINE__, $error);
            $this->retry($token, $error->getMessage(), $worker === null ? self::START_FAILED : IS_INACTIVE);
        }
    }

    private function publicationFrames(#[SensitiveParameter] string $wire): array
    {
        $frames = [];
        do {
            $packet = Packet::takeFrameBytes($wire);
            if ($packet === null || (ord($packet[0]) & 0xfe) !== 0x30 || count($frames) >= DataFlow::RECEIVE_BATCH_LIMIT) {
                throw new RuntimeException('The local MQTT transport process stopped responding.');
            }
            $frames[] = $packet;
        } while ($wire !== '');
        return $frames;
    }

    private function startWorker(): void
    {
        $configured = $this->configuredBroker();
        $route = $this->redirectRoute();
        $broker = $route['Target'] ?? $this->permanentBroker($configured) ?? $configured;
        $tls = $this->tlsSettings($broker['Host']);
        $path = $this->webSocketPath();
        $address = $broker['Address'];
        $protocol = $path === '' ? ($tls === null ? 'TCP' : 'TLS') : ($tls === null ? 'WS' : 'WSS');
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'Verbindung zum MQTT-Broker wird geöffnet.', ['Ziel' => $address, 'Transport' => $protocol]);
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
        $worker = Transport::start($address, $tls, IPS_GetKernelDir(), $path);
        $this->SetBuffer('Worker', json_encode([...$worker, 'Endpoint' => $address], JSON_THROW_ON_ERROR));
    }

    private function handleReply(#[SensitiveParameter] array $worker, #[SensitiveParameter] array $reply, string $token = ''): bool
    {
        if ($reply === [] || ($reply['Close'] ?? false)) {
            return false;
        }
        if (($reply['FastKeepAlive'] ?? false) === true) {
            $this->SetBuffer('FastKeepAlive', '1');
        }
        if (($reply['FrameBatch'] ?? false) === true) {
            $this->SetBuffer('FrameBatch', '1');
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
        if (($reply['Connected'] ?? false) === true) {
            $this->confirmPermanentBroker($worker['Endpoint'] ?? '');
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
        $route = [];
        if (is_array($reply['Redirect'] ?? null)) {
            try {
                $route = $this->planRedirect($reply['Redirect']);
            } catch (RuntimeException $redirectError) {
                $error = $redirectError->getMessage();
                $this->DebugFlowException(__FUNCTION__, __LINE__, $redirectError);
            }
        }
        $this->SetBuffer('RedirectRoute', $route === [] ? '' : json_encode($route, JSON_THROW_ON_ERROR));
        $wire = $reply['DisconnectPacket'] ?? '';
        $packet = is_string($wire) && preg_match('/\Ae001[89a-f][0-9a-f]\z/', $wire) === 1
            ? hex2bin($wire) : (($reply['Graceful'] ?? false) === true ? Packet::NORMAL_DISCONNECT : '');
        $this->disconnect($packet);
        $this->SetStatus($status);
        $delay = $route === [] ? self::RETRY_SECONDS : 0;
        $this->SetBuffer('RetryAfter', (string) (time() + $delay));
        $this->SetTimerInterval('TransportTick', self::CONNECT_INTERVAL);
        $this->notify($error === null ? 'Close' : 'Error', $token, ['Error' => $error]);
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Der Transport plant den nächsten Verbindungsversuch.', ['VerzögerungSekunden' => $delay]);
    }

    private function redirectRoute(): array
    {
        return json_decode($this->GetBuffer('RedirectRoute'), true) ?? [];
    }

    private function planRedirect(array $reply): array
    {
        if (!$this->ReadPropertyBoolean('FollowServerReference')) {
            throw new RuntimeException('Following MQTT broker redirections is disabled.');
        }
        $current = $this->worker()['Endpoint'] ?? '';
        $redirect = BrokerEndpoint::fromReference($current, 0);
        $route = $this->redirectRoute();
        $visited = [...($route['Visited'] ?? []), $current];
        if (count($visited) > self::MAX_REDIRECTIONS) {
            throw new RuntimeException('The MQTT broker redirection was stopped to avoid a loop.');
        }
        $reason = $reply['Reason'] ?? 0;
        $reference = $reply['Reference'] ?? null;
        if ($redirect === null || !is_string($reference) || !in_array($reason, [Packet::USE_ANOTHER_SERVER, Packet::SERVER_MOVED], true)) {
            throw new RuntimeException('The MQTT broker did not provide a usable redirect target.');
        }
        $repeated = false;
        foreach (explode(' ', $reference) as $entry) {
            $target = BrokerEndpoint::fromReference($entry, $redirect['Port']);
            if ($target === null) {
                continue;
            }
            if (in_array($target['Address'], $visited, true)) {
                $repeated = true;
                continue;
            }
            $permanent = ($route['Permanent'] ?? true) && $reason === Packet::SERVER_MOVED;
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'MQTT-Broker-Umleitung wird übernommen.', [
                'Ziel' => $target['Address'], 'MQTTGrundcode' => $reason, 'Dauerhaft' => $permanent
            ]);
            return ['Target' => $target, 'Visited' => $visited, 'Permanent' => $permanent];
        }
        throw new RuntimeException($repeated ? 'The MQTT broker redirection was stopped to avoid a loop.' : 'The MQTT broker did not provide a usable redirect target.');
    }

    private function permanentBroker(array $configured): ?array
    {
        $broker = json_decode($this->ReadAttributeString('PermanentBroker'), true);
        if (!$this->ReadPropertyBoolean('FollowServerReference') || ($broker['Origin'] ?? '') !== $this->brokerOrigin($configured)) {
            return null;
        }
        return BrokerEndpoint::fromReference($broker['Address'] ?? '', 0);
    }

    private function brokerOrigin(array $configured): string
    {
        $origin = ($this->ReadPropertyBoolean('UseTLS') ? 'tls:' : 'tcp:') . $configured['Address'];
        $path = $this->webSocketPath();
        return $path === '' ? $origin : $origin . '/' . hash('sha256', $path);
    }

    private function confirmPermanentBroker(string $address): void
    {
        $route = $this->redirectRoute();
        if (($route['Permanent'] ?? false) && $route['Target']['Address'] === $address) {
            $this->WriteAttributeString('PermanentBroker', json_encode([
                'Origin' => $this->brokerOrigin($this->configuredBroker()), 'Address' => $address
            ], JSON_THROW_ON_ERROR));
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Dauerhafte MQTT-Broker-Umleitung gespeichert.', ['Ziel' => $address]);
        }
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
        $this->SetBuffer('FastKeepAlive', '');
        $this->SetBuffer('FrameBatch', '');
        $this->SetBuffer('LegacyPoll', '');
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
