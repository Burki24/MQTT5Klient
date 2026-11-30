<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Session;

require_once __DIR__ . '/Packet.php';
require_once __DIR__ . '/Session.php';

class MQTT5Client extends IPSModuleStrict
{
    private const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
    private const SOCKET_TX = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    private const MESSAGE_RX = '{8EF6815F-42F3-4259-8D45-85C1DCDB028E}';
    private const WAITING = 201;
    private const REJECTED = 202;
    private const INVALID_CONFIGURATION = 203;
    private const KEEP_ALIVE = 30;
    private const TIMEOUT = 10;
    private const RECONNECT_DELAY = 5;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyBoolean('Enabled', false);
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
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
    }

    public function GetCompatibleParents(): string
    {
        return json_encode([
            'type'    => 'require',
            'modules' => [[
                'moduleID' => self::CLIENT_SOCKET,
                'initial'  => ['Host' => '127.0.0.1', 'Port' => 1883]
            ]]
        ], JSON_THROW_ON_ERROR);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->locked(function (): void
        {
            $state = $this->session();
            $this->selectParent();
            $this->SetTimerInterval('MqttTick', 0);
            $this->SetValue('SubscriptionsResult', '');
            $this->SetValue('PublicationResult', '');
            $this->reset();
            if (!$this->ReadPropertyBoolean('Enabled')) {
                if ($state->state['phase'] === 'online' && $this->HasActiveParent()) {
                    $this->send(Packet::frame(0xe0));
                }
                $this->report('The MQTT 5 client is disabled.', IS_INACTIVE);
                return;
            }
            try {
                $this->connectPacket();
                $this->session()->subscribe($this->subscriptions());
            } catch (RuntimeException $error) {
                $this->report($error->getMessage(), self::INVALID_CONFIGURATION);
                return;
            }
            if (in_array($state->state['phase'], ['online', 'connecting', 'reset'], true)) {
                $this->reset('reset');
            }
            $this->report('Waiting for the MQTT 5 connection.', self::WAITING);
            $this->SetTimerInterval('MqttTick', 1000);
        });
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        } elseif ($Message === FM_CONNECT || $Message === FM_DISCONNECT || ($Message === IM_CHANGESTATUS && ($Data[0] ?? 0) !== IS_ACTIVE)) {
            $this->locked(function () use ($Message): void
            {
                if ($Message !== IM_CHANGESTATUS) {
                    $this->selectParent();
                }
                $state = $this->session()->state;
                $this->reset('offline', $state['retry']);
                if ($this->GetTimerInterval('MqttTick') > 0 && $state['phase'] === 'online') {
                    $this->report('The TCP connection to the MQTT broker was closed.', self::WAITING);
                }
            });
        }
    }

    public function RequestAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        if ($Ident === 'MqttTick' && $this->GetTimerInterval('MqttTick') > 0) {
            $reopen = $this->locked(fn (): ?int => $this->tick());
            if ($reopen !== null) {
                try {
                    $this->reopenSocket($reopen);
                } catch (RuntimeException $error) {
                    $this->locked(fn () => $this->failed($error));
                }
            }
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
            if ($session->state['phase'] !== 'online' || !$this->HasActiveParent()) {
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

    public function ReceiveData(string $JSONString): string
    {
        $data = json_decode($JSONString, true);
        $hex = $data['Buffer'] ?? null;
        if (!is_string($hex) || strlen($hex) % 2 !== 0 || !ctype_xdigit($hex)) {
            return '';
        }
        $messages = $this->locked(function () use ($hex): array
        {
            $session = $this->session();
            if (!in_array($session->state['phase'], ['connecting', 'online'], true) || $this->GetTimerInterval('MqttTick') === 0) {
                return [];
            }
            $messages = [];
            $buffer = hex2bin($this->GetBuffer('Partial') . $hex);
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
        return '';
    }

    private function tick(): ?int
    {
        $session = $this->session();
        $state = $session->state;
        $now = time();
        if (!$this->HasActiveParent()) {
            if ($state['phase'] === 'online') {
                $this->report('The TCP connection to the MQTT broker was closed.', self::WAITING);
            }
            $parent = IPS_GetInstance($this->InstanceID)['ConnectionID'];
            if ($parent !== 0 && $now >= $state['retry'] && IPS_GetProperty($parent, 'Open') === true) {
                $this->reset('offline', $now + self::RECONNECT_DELAY);
                return $parent;
            }
            $this->reset('offline', $state['retry']);
            return null;
        }
        if ($now < $state['retry']) {
            return null;
        }
        try {
            switch ($state['phase']) {
                case 'reset':
                    // Reopen the TCP connection before sending another MQTT CONNECT.
                    $this->reset('offline', $now + 1);
                    return IPS_GetInstance($this->InstanceID)['ConnectionID'];
                case 'offline':
                    $session->state['phase'] = 'connecting';
                    $this->transmit($session, $this->connectPacket());
                    break;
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
        return null;
    }

    private function selectParent(): void
    {
        $old = (int) $this->GetBuffer('Parent');
        $current = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($old !== $current) {
            if ($old !== 0) {
                $this->UnregisterMessage($old, IM_CHANGESTATUS);
            }
            if ($current !== 0) {
                $this->RegisterMessage($current, IM_CHANGESTATUS);
            }
            $this->SetBuffer('Parent', (string) $current);
        }
    }

    private function reopenSocket(int $parent): void
    {
        if ($this->GetTimerInterval('MqttTick') === 0 || $parent !== IPS_GetInstance($this->InstanceID)['ConnectionID']
            || !IPS_GetProperty($parent, 'Open')) {
            return;
        }
        foreach (IPS_GetInstanceList() as $id) {
            if ($id !== $this->InstanceID && IPS_GetInstance($id)['ConnectionID'] === $parent) {
                $this->SetTimerInterval('MqttTick', 0);
                throw new RuntimeException('Use a dedicated Client Socket for this MQTT 5 client.');
            }
        }
        IPS_SetProperty($parent, 'Open', false);
        IPS_ApplyChanges($parent);
        IPS_SetProperty($parent, 'Open', true);
        IPS_ApplyChanges($parent);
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
        $response = $this->SendDataToParent(json_encode(['DataID' => self::SOCKET_TX, 'Buffer' => bin2hex($packet)], JSON_THROW_ON_ERROR));
        if ($response === 'false') {
            throw new RuntimeException('The MQTT packet could not be sent through the Client Socket.');
        }
    }

    private function session(): Session
    {
        return new Session(json_decode($this->GetBuffer('Session'), true) ?? [
            'phase'      => 'offline', 'retry' => 0, 'lastSent' => 0, 'ping' => 0, 'keepAlive' => self::KEEP_ALIVE,
            'identifier' => 0, 'limits' => [], 'subscribe' => [], 'incoming' => [], 'outgoing' => []
        ]);
    }

    private function reset(string $phase = 'offline', int $retry = 0): void
    {
        $this->SetBuffer('Partial', '');
        $this->SetBuffer('Session', '');
        $session = $this->session();
        $session->state['phase'] = $phase;
        $session->state['retry'] = $retry;
        $this->transmit($session, '');
    }

    private function failed(RuntimeException $error): void
    {
        $this->reset('reset', time() + self::RECONNECT_DELAY);
        $this->report($error->getMessage(), self::REJECTED, $error->getCode());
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
