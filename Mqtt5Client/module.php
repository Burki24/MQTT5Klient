<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\DataFlow;
use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Session;
use Burki24\SymconModuleHelper\DebugFlowHelper;

require_once __DIR__ . '/Packet.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/../libs/Mqtt5DataFlow.php';
if (!trait_exists(DebugFlowHelper::class, false)) {
    require_once __DIR__ . '/../libs/helper/DebugFlowHelper.php';
}

class MQTT5Client extends IPSModuleStrict
{
    use DebugFlowHelper;

    private const MESSAGE_RX = '{8EF6815F-42F3-4259-8D45-85C1DCDB028E}';
    private const KEEP_ALIVE = 30;
    private const TIMEOUT = 10;
    private const MESSAGE_VARIABLE_LIMIT = 1024 * 1024;
    private const PUBLISH_RESULT_LIFETIME = 300;
    private const PUBLISH_RESULT_LIMIT = 512;
    private const ZIGBEE_BRIDGE_LIMIT = 256;

    public function Create(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->registerConfiguration(), true);
    }

    public function ApplyChanges(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->applyConfiguration(), true);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        $function = __FUNCTION__;
        $this->DebugFlowCall($function, __LINE__, function () use ($TimeStamp, $SenderID, $Message, $Data, $function): void
        {
            parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
            if ($Message === IPS_KERNELSTARTED) {
                $this->DebugFlowEvent($function, __LINE__, 'AKTION', 'Symcon ist gestartet. Die MQTT-Konfiguration wird angewendet.');
                $this->ApplyChanges();
            }
        }, true, ['SymconMeldung' => $Message, 'Quelle' => $SenderID]);
    }

    public function GetCompatibleParents(): string
    {
        return json_encode(['type' => 'require', 'modules' => [[
            'moduleID' => DataFlow::SOCKET,
            'initial'  => [
                'Host'            => $this->ReadPropertyString('Host'),
                'Port'            => $this->ReadPropertyInteger('Port'),
                'UseTLS'          => $this->ReadPropertyBoolean('UseTLS'),
                'VerifyPeer'      => $this->ReadPropertyBoolean('VerifyPeer'),
                'VerifyHost'      => $this->ReadPropertyBoolean('VerifyHost'),
                'CAFile'          => $this->ReadPropertyString('CAFile'),
                'CertificateFile' => $this->ReadPropertyString('CertificateFile'),
                'KeyFile'         => $this->ReadPropertyString('KeyFile')
            ]
        ]]], JSON_THROW_ON_ERROR);
    }

    public function RequestAction(string $Ident, #[SensitiveParameter] mixed $Value): void
    {
        if ($Ident === 'Publish') {
            $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->handlePublish($Value), true, ['Aktion' => 'Publish']);
        }
    }

    public function ReceiveData(#[SensitiveParameter] string $JSONString): string
    {
        if (strlen($JSONString) > 2 * Packet::LIMIT + 1024) {
            return '';
        }
        $data = json_decode($JSONString, true);
        $event = $data['Event'] ?? null;
        if (($data['DataID'] ?? null) !== DataFlow::RX || !is_string($event)) {
            return '';
        }
        if ($event === 'Probe') {
            return $this->GetBuffer('Configured') === '1' ? '{"Ready":true}' : '';
        }
        if ($event === 'Tick') {
            return $this->receiveTransport($data);
        }
        return $this->DebugFlowCall(__FUNCTION__, __LINE__, fn (): string => $this->receiveTransport($data), false, [
            'Schnittstelle' => 'MQTT 5 Socket',
            'Ereignis'      => in_array($event, ['Open', 'Close', 'Error', 'Frame', 'Deliver'], true) ? $event : 'Unbekannt'
        ]);
    }

    public function ForwardData(#[SensitiveParameter] string $JSONString): string
    {
        if (strlen($JSONString) > 2 * Packet::LIMIT + 1024) {
            return '';
        }
        $data = json_decode($JSONString, true);
        $payload = $data['Payload'] ?? null;
        if (($data['DataID'] ?? null) !== DataFlow::NATIVE_TX || ($data['PacketType'] ?? null) !== 3
            || !is_string($data['Topic'] ?? null) || !is_int($data['QualityOfService'] ?? null) || !is_bool($data['Retain'] ?? null)
            || !is_string($payload) || ($payload !== '' && (!ctype_xdigit($payload) || strlen($payload) % 2 !== 0))) {
            return '';
        }
        $this->Publish($data['Topic'], hex2bin($payload), $data['QualityOfService'], $data['Retain'], '{}');
        return '';
    }

    public function Publish(string $Topic, string $Payload, int $QoS, bool $Retain, string $Properties): int
    {
        return $this->DebugFlowCall(
            __FUNCTION__,
            __LINE__,
            fn (): int => $this->locked(fn (): int => $this->publishMessage($Topic, $Payload, $QoS, $Retain, $Properties)),
            false,
            ['Schnittstelle' => 'MQTT-Broker', 'QoS' => $QoS, 'Retain' => $Retain, 'NutzdatenBytes' => strlen($Payload)]
        );
    }

    public function PublishTracked(string $Topic, #[SensitiveParameter] string $Payload, int $QoS, bool $Retain, string $Properties): string
    {
        if (!in_array($QoS, [1, 2], true)) {
            throw new RuntimeException($this->Translate('Enter a valid publish topic and QoS.'));
        }
        $reference = bin2hex(random_bytes(16));
        $this->DebugFlowCall(
            __FUNCTION__,
            __LINE__,
            fn (): int => $this->locked(fn (): int => $this->publishMessage($Topic, $Payload, $QoS, $Retain, $Properties, $reference)),
            false,
            ['Schnittstelle' => 'MQTT-Broker', 'QoS' => $QoS, 'Retain' => $Retain, 'NutzdatenBytes' => strlen($Payload)]
        );
        return $reference;
    }

    public function GetBrokerCapabilities(): array
    {
        $state = $this->session()->state;
        if ($state['phase'] !== 'online') {
            return [];
        }
        $limits = $state['limits'];
        return [
            'MaximumQoS'        => $limits['MaximumQoS'] ?? 2,
            'MaximumPacketSize' => $limits['MaximumPacketSize'] ?? null,
            'ReceiveMaximum'    => $limits['ReceiveMaximum'] ?? 65535,
            'RetainAvailable'   => ($limits['RetainAvailable'] ?? 1) === 1
        ];
    }

    public function GetZigbeeBridgeTopics(): array
    {
        return $this->locked(function (): array
        {
            if ($this->session()->state['phase'] !== 'online') {
                return [];
            }
            $now = time();
            $observed = json_decode($this->GetBuffer('ZigbeeBridgeTopics'), true) ?? [];
            return array_values(array_map(
                static fn (string $topic): string => strstr($topic, '/', true),
                array_keys(array_filter($observed, static fn (int $expires): bool => $expires === 0 || $expires > $now))
            ));
        });
    }

    public function GetPublishConfirmation(string $Reference): array
    {
        $confirmations = json_decode($this->GetBuffer('PublishConfirmations'), true);
        $entry = $confirmations[$Reference] ?? [];
        if (($entry['expiresAt'] ?? 0) <= time()) {
            return [];
        }
        return $entry['result'];
    }

    public function GetPublishStatus(string $Reference): array
    {
        return $this->locked(function () use ($Reference): array
        {
            foreach ($this->session()->state['outgoing'] as $id => $publication) {
                if (($publication['confirmation'] ?? null) === $Reference) {
                    return ['Status' => 'pending', 'PacketId' => $id];
                }
            }
            foreach (['PublishConfirmations', 'AbortedPublications'] as $buffer) {
                $entries = json_decode($this->GetBuffer($buffer), true);
                $entry = $entries[$Reference] ?? null;
                if ($entry === null) {
                    continue;
                }
                if ($entry['expiresAt'] <= time()) {
                    return ['Status' => 'expired'];
                }
                $result = $entry['result'];
                $status = isset($result['ReasonCode']) ? ($result['ReasonCode'] < 0x80 ? 'confirmed' : 'rejected') : 'aborted';
                return ['Status' => $status, ...$result];
            }
            return ['Status' => 'unknown'];
        });
    }

    private function registerConfiguration(): void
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
        $this->RegisterVariableInteger('LastInterruptionAt', $this->Translate('Last interruption'), [
            'PRESENTATION'    => VARIABLE_PRESENTATION_DATE_TIME,
            'DATE'            => 1,
            'MONTH_TEXT'      => false,
            'DAY_OF_THE_WEEK' => false,
            'TIME'            => 2
        ], 4);
        $this->RegisterVariableString('LastInterruptionReason', $this->Translate('Last interruption reason'), '', 5);
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    private function applyConfiguration(): void
    {
        parent::ApplyChanges();
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $function = __FUNCTION__;
        $this->locked(function () use ($function): void
        {
            foreach (['TransportRevision', 'Partial', 'Outbound', 'Configured'] as $name) {
                $this->SetBuffer($name, '');
            }
            $this->reset();
            $this->DebugFlowWriteValue('SubscriptionsResult', '', $function, __LINE__);
            $this->DebugFlowWriteValue('PublicationResult', '', $function, __LINE__);
            if (!$this->ReadPropertyBoolean('Enabled')) {
                $this->report('The MQTT 5 client is disabled.', IS_INACTIVE);
                return;
            }
            try {
                $this->connectPacket();
                $this->session()->subscribe($this->subscriptions());
            } catch (RuntimeException $error) {
                $this->debugFailure($function, __LINE__, $error, 'Die MQTT-Sitzung wird nicht gestartet.');
                $this->report($error->getMessage(), IS_INACTIVE);
                return;
            }
            $this->SetBuffer('Configured', '1');
            $this->report('Waiting for the MQTT 5 Socket and the broker connection.', IS_INACTIVE);
        });
    }

    private function handlePublish(#[SensitiveParameter] mixed $value): void
    {
        $parameters = is_string($value) ? json_decode($value, true) : null;
        if (!is_string($parameters['topic'] ?? null) || !is_string($parameters['payload'] ?? null)
            || !is_int($parameters['qos'] ?? null) || !is_bool($parameters['retain'] ?? null)) {
            throw new RuntimeException($this->Translate('Enter a valid publish topic and QoS.'));
        }
        $this->Publish($parameters['topic'], $parameters['payload'], $parameters['qos'], $parameters['retain'], '{}');
    }

    private function publishMessage(string $topic, string $payload, int $qos, bool $retain, string $propertiesJson, ?string $confirmation = null): int
    {
        $session = $this->session();
        try {
            if ($session->state['phase'] !== 'online') {
                throw new RuntimeException('Connect the MQTT 5 client before publishing.');
            }
            $properties = json_decode($propertiesJson, true);
            if (!is_array($properties)) {
                throw new RuntimeException('Enter the MQTT properties as a JSON object.');
            }
            [$id, $packet] = $session->publish($topic, $payload, $qos, $retain, $properties);
            if ($confirmation !== null) {
                $session->state['outgoing'][$id]['confirmation'] = $confirmation;
            }
            $result = $this->SendDataToParent(json_encode([
                'DataID' => DataFlow::TX, 'Token' => $session->state['token'], 'Buffer' => bin2hex($packet)
            ], JSON_THROW_ON_ERROR));
            if ($result !== '1') {
                throw new RuntimeException('The MQTT transport did not accept the packet.');
            }
        } catch (RuntimeException $error) {
            $this->debugFailure(__FUNCTION__, __LINE__, $error, 'Der Sendeauftrag wurde abgelehnt.');
            throw new RuntimeException($this->Translate($error->getMessage()), $error->getCode());
        }
        $this->saveSession($session, $packet);
        $this->debugMqtt('SENDEN', $this->messageForOutput([
            'Topic' => $topic, 'QoS' => $qos, 'Retain' => $retain, 'Properties' => $properties, 'Payload' => $payload
        ]));
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'MQTT-Nachricht an den Transport übergeben.', [
            'Schnittstelle' => 'MQTT 5 Socket', 'PaketID' => $id, 'QoS' => $qos
        ]);
        return $id;
    }

    private function receiveTransport(#[SensitiveParameter] array $data): string
    {
        $message = null;
        $event = $data['Event'];
        $token = $data['Token'] ?? null;
        if (!is_string($token)) {
            return '';
        }
        $reply = $this->locked(function () use ($data, $event, $token, &$message): array
        {
            if ($this->GetBuffer('Configured') !== '1') {
                return [];
            }
            $session = $this->session();
            if ($event === 'Error' || $event === 'Close') {
                if ($token === '' || $session->state['token'] === '' || $session->state['token'] === $token) {
                    if ($session->state['phase'] !== 'reset' || $event === 'Error') {
                        $error = $data['Error'] ?? '';
                        $this->reset();
                        $this->report(
                            is_string($error) && in_array($error, [
                                'The TCP connection to the MQTT broker was closed.',
                                'The TCP connection to the MQTT broker could not be opened.',
                                'The TLS connection to the MQTT broker could not be established.',
                                'The MQTT transport could not be started.',
                                'The MQTT transport executable is unavailable for this platform.',
                                'The bundled MQTT transport executable is missing or cannot be used.',
                                'The MQTT transport requires the PHP process functions.',
                                'The MQTT transport requires PHP HTTP streams (allow_url_fopen).',
                                'The Linux MQTT transport requires a shell and access to /proc/self/fd.',
                                'MQTT TLS client certificates require the PHP OpenSSL key functions.',
                                'The local MQTT transport process stopped responding.',
                                'The local MQTT transport process could not forward the packet.',
                                'Check the MQTT broker host and port.',
                                'Check the local MQTT TLS certificate and key files.',
                                'The MQTT packet exceeds the client limit of 1 MiB.',
                                'The broker sent an invalid MQTT length.'
                            ], true) ? $error : 'Waiting for the MQTT 5 Socket and the broker connection.',
                            IS_INACTIVE,
                            interrupted: $event === 'Error' && $session->state['phase'] === 'online'
                        );
                    }
                }
                return [];
            }
            try {
                if ($event === 'Open' && $token !== '') {
                    $this->reset('connecting', $token);
                    $session = $this->session();
                    $packet = $this->connectPacket();
                    $this->saveSession($session, $packet);
                    return ['Buffer' => bin2hex($packet)];
                }
                if ($token === '' || $token !== $session->state['token'] || !in_array($session->state['phase'], ['connecting', 'online'], true)) {
                    return ['Close' => true];
                }
                if ($event === 'Tick') {
                    $packet = $this->tick($session);
                    if ($packet !== '') {
                        $this->saveSession($session, $packet);
                    }
                    return ['Buffer' => bin2hex($packet)];
                }
                if ($event === 'Frame' || $event === 'Deliver') {
                    $response = $this->receiveFrame($session, $data['Buffer'] ?? null, $event === 'Deliver', $message);
                    if ($message !== null) {
                        $this->rememberZigbeeBridgeTopic($message);
                    }
                    return $response;
                }
            } catch (RuntimeException $error) {
                $this->failed($error, $session->state['phase'] === 'online');
                return ['Close' => true];
            }
            return [];
        });
        if ($message !== null) {
            $this->deliver($message);
        }
        return $reply === [] ? '' : json_encode($reply, JSON_THROW_ON_ERROR);
    }

    private function receiveFrame(Session $session, #[SensitiveParameter] mixed $wire, bool $deferred, ?array &$message): array
    {
        if (!is_string($wire) || !ctype_xdigit($wire) || strlen($wire) % 2 !== 0 || strlen($wire) > 2 * Packet::LIMIT) {
            throw new RuntimeException('The broker returned an unexpected MQTT 5 packet.');
        }
        $buffer = hex2bin($wire);
        $frame = Packet::takeFrame($buffer);
        if ($frame === null || $buffer !== '') {
            throw new RuntimeException('The broker returned an unexpected MQTT 5 packet.');
        }
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'MQTT-Paket vom I/O empfangen.', [
            'Quelle' => 'MQTT 5 Socket', 'Pakettyp' => $this->packetType($frame[0])
        ]);
        if ($deferred) {
            [, $message] = Session::readPublication(...$frame);
            return ['Received' => true];
        }
        $event = $session->receive(...$frame);
        if (isset($event['connected'])) {
            $this->DebugFlowWriteValue('SubscriptionsResult', '', __FUNCTION__, __LINE__);
            $this->report('Connected to the broker via MQTT 5.', IS_ACTIVE);
            $event['reply'] = $session->subscribe($this->subscriptions());
        }
        if (isset($event['subscriptions'])) {
            $reasons = array_column($event['subscriptions'], 'ReasonCode');
            $rejected = max($reasons) >= 0x80;
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, $rejected ? 'FEHLER' : 'EMPFANG', $rejected
                ? 'Der Broker hat Abonnements abgelehnt.'
                : 'Der Broker hat die Abonnements bestätigt.', ['MQTTGrundcodes' => array_count_values($reasons)]);
            $this->DebugFlowWriteValue('SubscriptionsResult', json_encode($event['subscriptions'], JSON_THROW_ON_ERROR), __FUNCTION__, __LINE__, false);
        }
        if (isset($event['publication'])) {
            if (isset($event['confirmation'])) {
                $this->storePublishResults('PublishConfirmations', [$event['confirmation'] => $event['publication']]);
            }
            $reason = $event['publication']['ReasonCode'];
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, $reason < 0x80 ? 'EMPFANG' : 'FEHLER', $reason < 0x80
                ? 'Der Broker hat die Veröffentlichung bestätigt.'
                : 'Der Broker hat die Veröffentlichung abgelehnt.', ['PaketID' => $event['publication']['PacketId'], 'MQTTGrundcode' => $reason]);
            $this->DebugFlowWriteValue('PublicationResult', json_encode($event['publication'], JSON_THROW_ON_ERROR), __FUNCTION__, __LINE__, false);
        }
        $message = $event['message'] ?? null;
        $packet = $event['reply'] ?? '';
        $this->saveSession($session, $packet);
        $response = ['Buffer' => bin2hex($packet)];
        if (isset($event['hold'])) {
            $response['Hold'] = $event['hold'];
        }
        if (isset($event['release'])) {
            $response['Release'] = $event['release'];
            $response['Deliver'] = $event['deliver'];
        }
        return $response;
    }

    private function storePublishResults(string $buffer, array $results): void
    {
        $expiresAt = time() + self::PUBLISH_RESULT_LIFETIME;
        $entries = json_decode($this->GetBuffer($buffer), true) ?? [];
        foreach ($results as $reference => $result) {
            $entries[$reference] = ['expiresAt' => $expiresAt, 'result' => $result];
        }
        $this->SetBuffer($buffer, json_encode(array_slice($entries, -self::PUBLISH_RESULT_LIMIT, null, true), JSON_THROW_ON_ERROR));
    }

    private function rememberZigbeeBridgeTopic(#[SensitiveParameter] array $message): void
    {
        $topic = $message['Topic'];
        $payload = $message['Payload'];
        if (strlen($topic) > 1024 || preg_match('~^[^/]+/bridge/state$~D', $topic) !== 1 || strlen($payload) > 1024) {
            return;
        }
        $state = json_decode($payload, true)['state'] ?? null;
        if ($payload !== '' && !in_array($state, ['online', 'offline'], true)) {
            return;
        }
        $observed = json_decode($this->GetBuffer('ZigbeeBridgeTopics'), true) ?? [];
        unset($observed[$topic]);
        $remaining = $message['Properties']['MessageExpiryInterval'] ?? null;
        if ($state === 'online' && $remaining !== 0) {
            $observed[$topic] = $remaining === null ? 0 : time() + $remaining;
        }
        $this->SetBuffer('ZigbeeBridgeTopics', json_encode(array_slice($observed, -self::ZIGBEE_BRIDGE_LIMIT, null, true), JSON_THROW_ON_ERROR));
    }

    private function deliver(#[SensitiveParameter] array $message): void
    {
        $payload = $message['Payload'];
        $message['ReceivedAt'] = microtime(true);
        $message = $this->messageForOutput($message);
        $this->debugMqtt('EMPFANG', $message);
        $json = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $size = strlen($json);
        if ($size < self::MESSAGE_VARIABLE_LIMIT) {
            $this->DebugFlowWriteValue('LastMessage', $json, __FUNCTION__, __LINE__, false, [
                'Quelle' => 'MQTT-Broker', 'QoS' => $message['QoS'], 'Retain' => $message['Retain'], 'NutzdatenBytes' => strlen($payload)
            ]);
        } else {
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Die Nachricht überschreitet die Größe der Statusvariable und wird über den Datenfluss weitergegeben.', [
                'Ziel' => 'LastMessage', 'NachrichtBytes' => $size, 'GrenzeBytes' => self::MESSAGE_VARIABLE_LIMIT
            ]);
        }
        $this->SendDataToChildren(json_encode(['DataID' => self::MESSAGE_RX, ...$message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->SendDataToChildren(json_encode([
            'DataID'  => DataFlow::NATIVE_RX, 'PacketType' => 3, 'Topic' => $message['Topic'],
            'Payload' => bin2hex($payload), 'QualityOfService' => $message['QoS'], 'Retain' => $message['Retain']
        ], JSON_THROW_ON_ERROR));
    }

    private function messageForOutput(#[SensitiveParameter] array $message): array
    {
        $payload = $message['Payload'];
        if (!mb_check_encoding($payload, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $payload)) {
            unset($message['Payload']);
            $message['PayloadHex'] = bin2hex($payload);
        }
        return $message;
    }

    private function debugMqtt(string $event, #[SensitiveParameter] array $message): void
    {
        try {
            $json = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $bytes = strlen($json);
            $id = uniqid('mqtt-');
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, $event, 'MQTT-Anwendungsnachricht im Debugkanal ausgegeben.', [
                'Nachrichtenkennung' => $id, 'NachrichtBytes' => $bytes
            ]);
            for ($offset = 0; $offset < $bytes; $offset += strlen($part)) {
                $part = mb_strcut($json, $offset, 16 * 1024, 'UTF-8');
                $this->SendDebug(sprintf(
                    '%s | %s | %s:%d | MQTT-Daten %s %d/%d',
                    static::class,
                    $event,
                    __FUNCTION__,
                    __LINE__,
                    $id,
                    $offset,
                    $bytes
                ), $part, 0);
            }
        } catch (Throwable) {
            // Ein Ausfall des Debugkanals darf die Nachrichtenzustellung nicht unterbrechen.
        }
    }

    private function tick(Session $session): string
    {
        $state = $session->state;
        $now = time();
        if ($state['phase'] === 'connecting' && $now - $state['lastSent'] >= self::TIMEOUT) {
            throw new RuntimeException('The TCP port is reachable, but the broker did not answer the MQTT 5 connection.');
        }
        if ($state['phase'] !== 'online') {
            return '';
        }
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
            return Packet::frame(0xc0);
        }
        return '';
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

    private function saveSession(Session $session, string $packet): void
    {
        if ($packet !== '') {
            $session->state['lastSent'] = time();
        }
        $this->SetBuffer('Session', json_encode($session->state, JSON_THROW_ON_ERROR));
    }

    private function packetType(int $header): string
    {
        return match ($header >> 4) {
            1       => 'CONNECT', 2 => 'CONNACK', 3 => 'PUBLISH', 4 => 'PUBACK', 5 => 'PUBREC', 6 => 'PUBREL', 7 => 'PUBCOMP',
            8       => 'SUBSCRIBE', 9 => 'SUBACK', 12 => 'PINGREQ', 13 => 'PINGRESP', 14 => 'DISCONNECT',
            default => 'Unbekannt'
        };
    }

    private function session(): Session
    {
        return new Session(json_decode($this->GetBuffer('Session'), true) ?? [
            'phase'      => 'offline', 'lastSent' => 0, 'ping' => 0, 'keepAlive' => self::KEEP_ALIVE,
            'identifier' => 0, 'limits' => [], 'subscribe' => [], 'incoming' => [], 'outgoing' => [], 'token' => ''
        ]);
    }

    private function reset(string $phase = 'offline', string $token = ''): void
    {
        $aborted = [];
        foreach ($this->session()->state['outgoing'] as $id => $publication) {
            if (isset($publication['confirmation'])) {
                $aborted[$publication['confirmation']] = ['PacketId' => $id];
            }
        }
        if ($aborted !== []) {
            $this->storePublishResults('AbortedPublications', $aborted);
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Ausstehende MQTT-Sendungen durch das Sitzungsende abgebrochen.', [
                'Anzahl' => count($aborted)
            ]);
        }
        $this->SetBuffer('Session', '');
        $this->SetBuffer('ZigbeeBridgeTopics', '');
        $session = $this->session();
        $session->state['phase'] = $phase;
        $session->state['token'] = $token;
        $this->saveSession($session, '');
    }

    private function failed(RuntimeException $error, bool $interrupted): void
    {
        $this->debugFailure(__FUNCTION__, __LINE__, $error, 'Die aktuelle Sitzung wird zurückgesetzt.');
        $this->reset('reset');
        $this->report($error->getMessage(), IS_INACTIVE, $error->getCode(), $interrupted);
    }

    private function report(string $message, int $status, int $reason = 0, bool $interrupted = false): void
    {
        $debugMessage = $this->debugMessage($message);
        $message = $this->Translate($message) . ($reason === 0 ? '' : sprintf(' (0x%02X)', $reason));
        if ($interrupted) {
            $this->DebugFlowWriteValue('LastInterruptionReason', $message, __FUNCTION__, __LINE__, false, ['MQTTGrundcode' => $reason]);
            $this->DebugFlowWriteValue('LastInterruptionAt', time(), __FUNCTION__, __LINE__);
        }
        $this->DebugFlowWriteValue('Connection', $message, __FUNCTION__, __LINE__, false, ['Verbindung' => $debugMessage, 'MQTTGrundcode' => $reason]);
        $this->SetStatus($status);
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Symcon-Instanzstatus gesetzt.', ['Ziel' => 'Instanzstatus', 'Wert' => $status]);
    }

    private function debugFailure(string $function, int $line, RuntimeException $error, string $outcome): void
    {
        $this->DebugFlowEvent($function, $line, 'FEHLER', $this->debugMessage($error->getMessage()) . ' ' . $outcome, [
            'Schnittstelle' => 'MQTT-Klient', 'MQTTGrundcode' => $error->getCode(), 'Fehlertyp' => $error::class,
            'Quelldatei'    => basename($error->getFile()), 'Fehlerzeile' => $error->getLine()
        ]);
    }

    private function debugMessage(string $message): string
    {
        static $messages = null;
        try {
            $messages ??= json_decode((string) @file_get_contents(__DIR__ . '/locale.json'), true, flags: JSON_THROW_ON_ERROR)['translations']['de'];
            return $messages[$message] ?? 'Für dieses Ereignis liegt keine freigegebene Ursache vor.';
        } catch (Throwable) {
            return 'Für dieses Ereignis liegt keine freigegebene Ursache vor.';
        }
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
