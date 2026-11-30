<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Session;
use Burki24\MosquittoBroker\Mqtt5\Transport;

require_once __DIR__ . '/Packet.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/Transport.php';

class MQTT5Client extends IPSModuleStrict
{
    private const MESSAGE_RX = '{8EF6815F-42F3-4259-8D45-85C1DCDB028E}';
    private const KEEP_ALIVE = 30;
    private const TIMEOUT = 10;
    private const RECONNECT_DELAY = 5;

    public function Create(): void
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
        $this->RegisterPropertyString('ClientID', '');
        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('Subscriptions', '[]');
        $this->RegisterVariableString('Connection', $this->Translate('Connection'), '', 0);
        $this->RegisterVariableString('LastMessage', $this->Translate('Last message'), '', 1);
        $this->RegisterVariableString('SubscriptionsResult', $this->Translate('Subscription results'), '', 2);
        $this->RegisterVariableString('PublicationResult', $this->Translate('Publish confirmation'), '', 3);
        $this->RegisterTimer('MqttTick', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'MqttTick\', 0);');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function Destroy(): void
    {
        $this->SetBuffer('TransportRevision', '');
        parent::Destroy();
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->locked(function (): void
        {
            $this->SetBuffer('TransportRevision', '');
            $this->SetTimerInterval('MqttTick', 0);
            $this->SetValue('SubscriptionsResult', '');
            $this->SetValue('PublicationResult', '');
            $this->reset();
            if (!$this->ReadPropertyBoolean('Enabled')) {
                $this->report('The MQTT 5 client is disabled.', IS_INACTIVE);
                return;
            }
            try {
                $this->endpoint();
                $this->connectPacket();
                $this->session()->subscribe($this->subscriptions());
            } catch (RuntimeException $error) {
                $this->report($error->getMessage(), IS_INACTIVE);
                return;
            }
            $this->SetBuffer('TransportRevision', bin2hex(random_bytes(16)));
            $this->report('Waiting for the MQTT 5 connection.', IS_INACTIVE);
            $this->SetTimerInterval('MqttTick', 1000);
        });
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function RequestAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        if ($Ident === 'MqttTick') {
            $this->locked(fn () => $this->scheduleTransport());
            return;
        }
        if ($Ident === 'RunTransport' && is_string($Value)) {
            $this->runTransport($Value);
            return;
        }
        if ($Ident === 'Publish') {
            $parameters = is_string($Value) ? json_decode($Value, true) : null;
            if (!is_array($parameters)) {
                throw new RuntimeException($this->Translate('Enter a valid publish topic and QoS.'));
            }
            $this->Publish($parameters['topic'], $parameters['payload'], $parameters['qos'], $parameters['retain'], '{}');
        }
    }

    public function Publish(string $Topic, string $Payload, int $QoS, bool $Retain, string $Properties): int
    {
        return $this->locked(function () use ($Topic, $Payload, $QoS, $Retain, $Properties): int
        {
            $session = $this->session();
            if ($session->state['phase'] !== 'online') {
                throw new RuntimeException($this->Translate('Connect the MQTT 5 client before publishing.'));
            }
            $properties = json_decode($Properties, true);
            if (!is_array($properties)) {
                throw new RuntimeException($this->Translate('Enter the MQTT properties as a JSON object.'));
            }
            try {
                [$id, $packet] = $session->publish($Topic, $Payload, $QoS, $Retain, $properties);
            } catch (RuntimeException $error) {
                throw new RuntimeException($this->Translate($error->getMessage()), $error->getCode());
            }
            try {
                $this->transmit($session, $packet);
            } catch (RuntimeException $error) {
                $this->failed($error);
                throw new RuntimeException($this->Translate($error->getMessage()));
            }
            return $id;
        });
    }

    private function receive(#[SensitiveParameter] string $bytes, string $revision): void
    {
        $messages = $this->locked(function () use ($bytes, $revision): array
        {
            $session = $this->session();
            if (!$this->transportActive($revision) || !in_array($session->state['phase'], ['connecting', 'online'], true)) {
                return [];
            }
            $messages = [];
            $buffer = hex2bin($this->GetBuffer('Partial')) . $bytes;
            try {
                while (($frame = Packet::takeFrame($buffer)) !== null) {
                    $event = $session->receive(...$frame);
                    if (isset($event['connected'])) {
                        $this->SetValue('SubscriptionsResult', '');
                        $this->report('Connected to the broker via MQTT 5.', IS_ACTIVE);
                        $event['reply'] = $session->subscribe($this->subscriptions());
                    }
                    if (isset($event['subscriptions'])) {
                        $this->SetValue('SubscriptionsResult', json_encode($event['subscriptions'], JSON_THROW_ON_ERROR));
                    }
                    if (isset($event['publication'])) {
                        $this->SetValue('PublicationResult', json_encode($event['publication'], JSON_THROW_ON_ERROR));
                    }
                    if (isset($event['message'])) {
                        $message = $event['message'];
                        $message['ReceivedAt'] = microtime(true);
                        $this->SetValue('LastMessage', json_encode($message, JSON_THROW_ON_ERROR));
                        $messages[] = $message;
                    }
                    $this->transmit($session, $event['reply'] ?? '');
                }
                $this->SetBuffer('Partial', bin2hex($buffer));
            } catch (RuntimeException $error) {
                $this->failed($error);
            }
            return $messages;
        });
        foreach ($messages as $message) {
            $this->SendDataToChildren(json_encode(['DataID' => self::MESSAGE_RX, ...$message], JSON_THROW_ON_ERROR));
        }
    }

    private function tick(): void
    {
        $session = $this->session();
        $state = $session->state;
        $now = time();
        try {
            switch ($state['phase']) {
                case 'connecting':
                    if ($now - $state['lastSent'] >= self::TIMEOUT) {
                        throw new RuntimeException('The TCP port is reachable, but the broker did not answer the MQTT 5 connection.');
                    }
                    break;
                case 'online':
                    if ($state['ping'] > 0 && $now - $state['ping'] >= self::TIMEOUT) {
                        throw new RuntimeException('The broker did not answer the MQTT keepalive.');
                    }
                    foreach ($state['outgoing'] as $publication) {
                        if ($now - $publication['since'] >= self::TIMEOUT) {
                            throw new RuntimeException('The broker did not confirm an MQTT publication.');
                        }
                    }
                    if ($state['ping'] === 0 && $state['keepAlive'] > 0 && $now - $state['lastSent'] >= max(1, $state['keepAlive'] - 1)) {
                        $session->state['ping'] = $now;
                        $this->transmit($session, Packet::frame(0xc0));
                    }
                    break;
            }
        } catch (RuntimeException $error) {
            $this->failed($error);
        }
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
        $revision = $this->GetBuffer('TransportRevision');
        $worker = $this->workerSemaphore();
        if ($revision === '' || !IPS_SemaphoreEnter($worker, 1)) {
            return;
        }
        IPS_SemaphoreLeave($worker);
        $script = sprintf('IPS_RequestAction(%d, "RunTransport", "%s");', $this->InstanceID, $revision);
        if (!IPS_RunScriptText($script)) {
            $this->report('The MQTT transport could not be started.', IS_INACTIVE);
        }
    }

    private function transportActive(string $revision): bool
    {
        return $revision !== '' && IPS_GetKernelRunlevel() === KR_READY && IPS_InstanceExists($this->InstanceID)
            && $revision === $this->GetBuffer('TransportRevision');
    }

    private function workerSemaphore(): string
    {
        return 'Mqtt5Client.Transport.' . $this->InstanceID;
    }

    private function runTransport(string $revision): void
    {
        $worker = $this->workerSemaphore();
        if (!$this->transportActive($revision) || !IPS_SemaphoreEnter($worker, 1)) {
            return;
        }
        try {
            while ($this->transportActive($revision)) {
                try {
                    $endpoint = $this->locked(fn (): ?array => $this->transportActive($revision) ? $this->endpoint() : null);
                    if ($endpoint === null) {
                        return;
                    }
                    $stream = Transport::open(...$endpoint);
                    try {
                        $this->runConnection($stream, $revision);
                    } finally {
                        fclose($stream);
                    }
                } catch (RuntimeException $error) {
                    $this->locked(function () use ($error, $revision): void
                    {
                        if ($this->transportActive($revision) && $this->session()->state['phase'] !== 'reset') {
                            $this->reset();
                            $this->report($error->getMessage(), IS_INACTIVE);
                        }
                    });
                }
                $retry = time() + self::RECONNECT_DELAY;
                while ($this->transportActive($revision) && time() < $retry) {
                    IPS_Sleep(250);
                }
            }
        } finally {
            IPS_SemaphoreLeave($worker);
        }
    }

    /** @param resource $stream */
    private function runConnection($stream, string $revision): void
    {
        $started = $this->locked(function () use ($revision): bool
        {
            if (!$this->transportActive($revision)) {
                return false;
            }
            $this->reset('connecting');
            $this->transmit($this->session(), $this->connectPacket());
            return true;
        });
        if (!$started) {
            return;
        }
        $outbound = '';
        while ($this->transportActive($revision)) {
            $queue = $this->locked(function () use ($revision, $outbound): ?string
            {
                if (!$this->transportActive($revision)) {
                    return null;
                }
                $this->tick();
                if ($this->session()->state['phase'] === 'reset') {
                    return null;
                }
                if ($outbound !== '') {
                    return '';
                }
                $bytes = $this->GetBuffer('Outbound');
                $this->SetBuffer('Outbound', '');
                return hex2bin($bytes);
            });
            if ($queue === null) {
                return;
            }
            $outbound .= $queue;
            $data = Transport::exchange($stream, $outbound);
            if ($data !== '') {
                $this->receive($data, $revision);
            }
        }
    }

    private function connectPacket(): string
    {
        $id = $this->ReadPropertyString('ClientID');
        if ($id === '') {
            $id = 'symcon-' . substr(hash('sha256', gethostname() . ':' . IPS_GetKernelDir() . ':' . $this->InstanceID), 0, 16);
        }
        return Packet::connect($id, $this->ReadPropertyString('Username'), $this->ReadPropertyString('Password'), self::KEEP_ALIVE);
    }

    private function subscriptions(): array
    {
        $rows = json_decode($this->ReadPropertyString('Subscriptions'), true);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Enter a valid subscription topic filter and QoS.');
        }
        return $rows;
    }

    private function transmit(Session $session, string $packet): void
    {
        if ($packet !== '') {
            $session->state['lastSent'] = time();
        }
        $this->SetBuffer('Session', json_encode($session->state, JSON_THROW_ON_ERROR));
        if ($packet !== '') {
            $this->send($packet);
        }
    }

    private function send(#[SensitiveParameter] string $packet): void
    {
        $queue = $this->GetBuffer('Outbound');
        if (strlen($queue) + 2 * strlen($packet) > 4 * Packet::LIMIT) {
            throw new RuntimeException('The MQTT send queue is full.');
        }
        $this->SetBuffer('Outbound', $queue . bin2hex($packet));
    }

    private function session(): Session
    {
        return new Session(json_decode($this->GetBuffer('Session'), true) ?? [
            'phase'      => 'offline', 'lastSent' => 0, 'ping' => 0, 'keepAlive' => self::KEEP_ALIVE,
            'identifier' => 0, 'limits' => [], 'subscribe' => [], 'incoming' => [], 'outgoing' => []
        ]);
    }

    private function reset(string $phase = 'offline'): void
    {
        $this->SetBuffer('Partial', '');
        $this->SetBuffer('Outbound', '');
        $this->SetBuffer('Session', '');
        $session = $this->session();
        $session->state['phase'] = $phase;
        $this->transmit($session, '');
    }

    private function failed(RuntimeException $error): void
    {
        $this->reset('reset');
        $this->report($error->getMessage(), IS_INACTIVE, $error->getCode());
    }

    private function report(string $message, int $status, int $reason = 0): void
    {
        $message = $this->Translate($message) . ($reason === 0 ? '' : sprintf(' (0x%02X)', $reason));
        $this->SetValue('Connection', $message);
        $this->SetStatus($status);
    }

    private function locked(callable $operation): mixed
    {
        $semaphore = 'Mqtt5Client.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, 5000)) {
            throw new RuntimeException($this->Translate('Another MQTT client operation is in progress.'));
        }
        try {
            return $operation();
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }
}
