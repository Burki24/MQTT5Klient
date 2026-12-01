<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\DataFlow;
use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Transport;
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
    private const QUEUE_PART_BYTES = 240 * 1024;
    private const QUEUE_LIMIT_BYTES = 2 * self::QUEUE_PART_BYTES;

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
        }, true);
    }

    public function Destroy(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, function (): void
        {
            $this->SetBuffer('Revision', '');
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
            }
        }, true, ['SymconMeldung' => $Message]);
    }

    public function RequestAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        if ($Ident === 'TransportTick') {
            $this->scheduleTransport();
            return;
        }
        if ($Ident === 'RunTransport' && is_string($Value)) {
            $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->runTransport($Value), true, ['Aktion' => 'RunTransport']);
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
        $this->locked(fn () => $this->clearQueue());
        $this->SetTimerInterval('TransportTick', 0);
        $this->SetStatus(IS_INACTIVE);
        $this->notify('Close');
        if (!$this->ReadPropertyBoolean('Enabled')) {
            return;
        }
        try {
            $this->endpoint();
        } catch (RuntimeException $error) {
            $this->notify('Error', '', ['Error' => $error->getMessage()]);
            $this->SetStatus(201);
            return;
        }
        $this->SetBuffer('Revision', bin2hex(random_bytes(16)));
        $this->SetTimerInterval('TransportTick', 1000);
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
        $address = 'tcp://' . ($ipv6 ? '[' . $host . ']' : $host) . ':' . $port;
        if (!$this->ReadPropertyBoolean('UseTLS')) {
            return [$address, null];
        }
        $tls = [
            'peer_name'        => rtrim($host, '.'),
            'verify_peer'      => $this->ReadPropertyBoolean('VerifyPeer'),
            'verify_peer_name' => $this->ReadPropertyBoolean('VerifyHost'),
            'passphrase'       => $this->ReadPropertyString('KeyPassword')
        ];
        foreach (['CAFile' => 'cafile', 'CertificateFile' => 'local_cert', 'KeyFile' => 'local_pk'] as $property => $option) {
            $file = trim($this->ReadPropertyString($property));
            if ($file !== '') {
                if (!preg_match('~^(?:/|[A-Z]:[/\\\\])~i', $file) || !is_file($file) || !is_readable($file)) {
                    throw new RuntimeException('Check the local MQTT TLS certificate and key files.');
                }
                $tls[$option] = $file;
            }
        }
        if (isset($tls['local_pk']) && !isset($tls['local_cert'])) {
            throw new RuntimeException('Check the local MQTT TLS certificate and key files.');
        }
        return [$address, $tls];
    }

    private function scheduleTransport(): void
    {
        $revision = $this->GetBuffer('Revision');
        $worker = $this->workerSemaphore();
        if ($revision === '' || !IPS_SemaphoreEnter($worker, 1)) {
            return;
        }
        IPS_SemaphoreLeave($worker);
        $this->DebugFlowCall(__FUNCTION__, __LINE__, function () use ($revision): void
        {
            $script = sprintf('IPS_RequestAction(%d, "RunTransport", "%s");', $this->InstanceID, $revision);
            if (!IPS_RunScriptText($script)) {
                $this->notify('Error', '', ['Error' => 'The MQTT transport could not be started.']);
            }
        }, true, ['Auslöser' => 'TransportTick']);
    }

    private function runTransport(string $revision): void
    {
        $worker = $this->workerSemaphore();
        if (!$this->active($revision) || !IPS_SemaphoreEnter($worker, 1)) {
            return;
        }
        try {
            while ($this->active($revision)) {
                if (($this->notify('Probe')['Ready'] ?? false) !== true) {
                    return;
                }
                $token = bin2hex(random_bytes(16));
                $error = null;
                try {
                    $endpoint = $this->endpoint();
                    $transport = $endpoint[1] === null ? 'TCP' : 'TLS';
                    $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'Verbindung zum MQTT-Broker wird geöffnet.', ['Transport' => $transport]);
                    $stream = Transport::open(...$endpoint);
                    try {
                        if ($this->active($revision)) {
                            $this->locked(fn () => $this->SetBuffer('Connection', $token));
                            $this->SetStatus(IS_ACTIVE);
                            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'Transportverbindung aufgebaut.', ['Transport' => $transport]);
                            $this->exchange($stream, $revision, $token);
                        }
                    } finally {
                        fclose($stream);
                    }
                } catch (RuntimeException $exception) {
                    $error = $exception->getMessage();
                    $this->DebugFlowException(__FUNCTION__, __LINE__, $exception);
                } finally {
                    if ($this->active($revision)) {
                        $this->locked(fn () => $this->clearQueue());
                        $this->SetStatus(IS_INACTIVE);
                        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Transportverbindung beendet.');
                        $this->notify($error === null ? 'Close' : 'Error', $token, ['Error' => $error]);
                    }
                }
                $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Der Transport versucht es nach der Wartezeit erneut.', ['VerzögerungSekunden' => self::RETRY_SECONDS]);
                $retry = microtime(true) + self::RETRY_SECONDS;
                while ($this->active($revision) && microtime(true) < $retry) {
                    IPS_Sleep(250);
                }
            }
        } finally {
            IPS_SemaphoreLeave($worker);
        }
    }

    /** @param resource $stream */
    private function exchange($stream, string $revision, string $token): void
    {
        $reply = $this->notify('Open', $token);
        $outbound = $this->replyBytes($reply);
        $buffer = '';
        $held = [];
        $lastTick = time();
        while ($this->active($revision) && $reply !== [] && !($reply['Close'] ?? false)) {
            $now = time();
            if ($now !== $lastTick) {
                $lastTick = $now;
                $reply = $this->notify('Tick', $token);
                if ($reply === [] || ($reply['Close'] ?? false)) {
                    return;
                }
                $outbound .= $this->replyBytes($reply);
            }
            if ($outbound === '') {
                $outbound = $this->locked(function (): string
                {
                    $bytes = $this->GetBuffer('QueueFirst') . $this->GetBuffer('QueueSecond');
                    $this->SetBuffer('QueueFirst', '');
                    $this->SetBuffer('QueueSecond', '');
                    return hex2bin($bytes);
                });
            }
            $buffer .= Transport::exchange($stream, $outbound);
            while (($wire = Packet::takeFrameBytes($buffer)) !== null) {
                $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'Vollständiges MQTT-Paket an den Splitter übergeben.', ['PaketBytes' => strlen($wire)]);
                $reply = $this->notify('Frame', $token, ['Buffer' => bin2hex($wire)]);
                if ($reply === [] || ($reply['Close'] ?? false)) {
                    return;
                }
                $outbound .= $this->replyBytes($reply);
                if (isset($reply['Hold']) && is_int($reply['Hold']) && count($held) < Packet::RECEIVE_MAXIMUM) {
                    $held[$reply['Hold']] ??= $wire;
                }
                if (isset($reply['Release']) && is_int($reply['Release'])) {
                    $id = $reply['Release'];
                    if (($reply['Deliver'] ?? false) && isset($held[$id])) {
                        $this->notify('Deliver', $token, ['Buffer' => bin2hex($held[$id])]);
                    }
                    unset($held[$id]);
                }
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

    private function replyBytes(array $reply): string
    {
        $wire = $reply['Buffer'] ?? '';
        return is_string($wire) && ctype_xdigit($wire) && strlen($wire) % 2 === 0 && strlen($wire) <= 2 * Packet::LIMIT ? hex2bin($wire) : '';
    }

    private function clearQueue(): void
    {
        $this->SetBuffer('Connection', '');
        $this->SetBuffer('QueueFirst', '');
        $this->SetBuffer('QueueSecond', '');
    }

    private function active(string $revision): bool
    {
        return $revision !== '' && IPS_GetKernelRunlevel() === KR_READY && IPS_InstanceExists($this->InstanceID)
            && $revision === $this->GetBuffer('Revision');
    }

    private function workerSemaphore(): string
    {
        return 'Mqtt5Socket.Transport.' . $this->InstanceID;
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
