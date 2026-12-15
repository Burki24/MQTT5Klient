<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\DataFlow;
use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\ProtocolError;
use Burki24\MosquittoBroker\Mqtt5\ScramSha256;
use Burki24\MosquittoBroker\Mqtt5\Session;
use Burki24\MosquittoBroker\Mqtt5\SessionFrames;
use Burki24\MosquittoBroker\Mqtt5\TopicObserver;
use Burki24\SymconModuleHelper\DebugFlowHelper;

require_once __DIR__ . '/Packet.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/SessionFrames.php';
require_once __DIR__ . '/TopicObserver.php';
require_once __DIR__ . '/../libs/Mqtt5DataFlow.php';
if (!trait_exists(DebugFlowHelper::class, false)) {
    require_once __DIR__ . '/../libs/helper/DebugFlowHelper.php';
}

class MQTT5Client extends IPSModuleStrict
{
    use DebugFlowHelper;
    use TopicObserver;

    private const MESSAGE_RX = '{8EF6815F-42F3-4259-8D45-85C1DCDB028E}';
    private const KEEP_ALIVE = 30;
    private const TIMEOUT = 10;
    private const MESSAGE_VARIABLE_LIMIT = 1024 * 1024;
    private const PUBLISH_RESULT_LIFETIME = 300;
    private const PUBLISH_RESULT_LIMIT = 512;
    private const ZIGBEE_BRIDGE_LIMIT = 256;
    private const SESSION_EXPIRY_NEVER = 4294967295;

    public function Create(): void
    {
        $this->DebugFlowCall(__FUNCTION__, __LINE__, fn () => $this->registerConfiguration(), true);
    }

    public function Destroy(): void
    {
        $this->frames()->clear();
        parent::Destroy();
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
        } elseif ($Ident === 'Reauthenticate') {
            $this->Reauthenticate();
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
            $reply = $this->receiveTransport($data);
        } else {
            $reply = $this->DebugFlowCall(__FUNCTION__, __LINE__, fn (): array => $event === 'FrameBatch'
                ? $this->receiveBatch($data) : $this->receiveTransport($data), false, [
                    'Schnittstelle' => 'MQTT 5 Socket',
                    'Ereignis'      => in_array($event, ['Open', 'Close', 'Disconnect', 'Error', 'Frame', 'FrameBatch', 'FrameError', 'Deliver'], true) ? $event : 'Unbekannt'
                ]);
        }
        return $reply === [] ? '' : json_encode($reply, JSON_THROW_ON_ERROR);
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

    public function Reauthenticate(): bool
    {
        return $this->DebugFlowCall(__FUNCTION__, __LINE__, fn (): bool => $this->locked(function (): bool
        {
            $session = $this->session();
            try {
                $exchange = $this->authenticationExchange();
                if ($exchange === null) {
                    throw new RuntimeException('Connect with SCRAM-SHA-256 before re-authenticating.');
                }
                $packet = $session->reauthenticate($exchange);
                $this->sendPacket($session, $packet);
            } catch (RuntimeException $error) {
                throw new RuntimeException($this->Translate($error->getMessage()), $error->getCode());
            }
            $this->saveSession($session, $packet);
            $this->report('MQTT 5 re-authentication is in progress.', IS_ACTIVE);
            return true;
        }), false);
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

    public function Subscribe(string $Topic, int $QoS, bool $NoLocal = false): int
    {
        return $this->changeSubscription($Topic, ['Topic' => $Topic, 'QoS' => $QoS, 'NoLocal' => $NoLocal]);
    }

    public function SubscribeWithOptions(string $Topic, int $QoS, bool $NoLocal, bool $RetainAsPublished, int $RetainHandling, int $SubscriptionIdentifier): int
    {
        return $this->changeSubscription($Topic, [
            'Topic'                  => $Topic,
            'QoS'                    => $QoS,
            'NoLocal'                => $NoLocal,
            'RetainAsPublished'      => $RetainAsPublished,
            'RetainHandling'         => $RetainHandling,
            'SubscriptionIdentifier' => $SubscriptionIdentifier
        ]);
    }

    public function Unsubscribe(string $Topic): int
    {
        return $this->changeSubscription($Topic, null);
    }

    public function GetSubscriptionConfirmation(int $PacketId): array
    {
        return json_decode($this->GetBuffer('SubscriptionConfirmations'), true)[$PacketId] ?? [];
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
            $session = $this->session();
            if ($session->state['phase'] !== 'connecting' && $this->sessionExpired($session)) {
                $this->reset();
                $session = $this->session();
            }
            foreach ($session->state['outgoing'] as $id => $publication) {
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
        $this->RegisterPropertyInteger('SessionExpiryInterval', 0);
        $this->RegisterPropertyInteger('ReceiveTopicAliasMaximum', Packet::TOPIC_ALIAS_LIMIT);
        $this->RegisterPropertyBoolean('WillEnabled', false);
        $this->RegisterPropertyString('WillTopic', '');
        $this->RegisterPropertyString('WillPayload', '');
        $this->RegisterPropertyInteger('WillQoS', 0);
        $this->RegisterPropertyBoolean('WillRetain', false);
        $this->RegisterPropertyInteger('WillDelay', 0);
        $this->RegisterPropertyInteger('WillPayloadFormat', -1);
        $this->RegisterPropertyString('WillMessageExpiry', '');
        $this->RegisterPropertyString('WillContentType', '');
        $this->RegisterPropertyString('WillResponseTopic', '');
        $this->RegisterPropertyString('WillCorrelationData', '');
        $this->RegisterPropertyString('WillUserProperties', '[]');
        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('AuthenticationMethod', '');
        $this->RegisterPropertyString('Subscriptions', '[]');
        $this->RegisterPropertyBoolean('UpdateLastMessage', true);
        $this->RegisterPropertyString('LastMessageTopicFilter', '');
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
            $session = $this->session();
            if ($session->state['phase'] === 'online') {
                $this->SetBuffer('ClosingToken', $session->state['token']);
                $this->SetBuffer('ClosingGracefully', $session->permitsPacketSize(strlen(Packet::NORMAL_DISCONNECT)) ? '1' : '');
            }
            foreach (['TransportRevision', 'Partial', 'Outbound', 'Configured', 'RuntimeSubscriptions', 'SubscriptionConfirmations'] as $name) {
                $this->SetBuffer($name, '');
            }
            $this->reset();
            $this->frames()->clear();
            $this->DebugFlowWriteValue('SubscriptionsResult', '', $function, __LINE__);
            $this->DebugFlowWriteValue('PublicationResult', '', $function, __LINE__);
            if (!$this->ReadPropertyBoolean('Enabled')) {
                $this->report('The MQTT 5 client is disabled.', IS_INACTIVE);
                return;
            }
            try {
                $this->connectPacket(authentication: $this->authenticationExchange());
                $this->session()->subscribe($this->subscriptions());
                if ($this->ReadPropertyInteger('SessionExpiryInterval') > 0) {
                    $this->frames()->prepare();
                }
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
        $stored = '';
        try {
            if ($session->state['phase'] !== 'online') {
                throw new RuntimeException('Connect the MQTT 5 client before publishing.');
            }
            if (in_array(0, array_column($session->state['outgoing'], 'since'), true)) {
                throw new RuntimeException('The MQTT client is resending pending publications.');
            }
            $properties = json_decode($propertiesJson, true);
            if (!is_array($properties)) {
                throw new RuntimeException('Enter the MQTT properties as a JSON object.');
            }
            [$id, $packet, $plain] = $session->publish($topic, $payload, $qos, $retain, $properties, DataFlow::SEND_LIMIT);
            if ($confirmation !== null) {
                $session->state['outgoing'][$id]['confirmation'] = $confirmation;
            }
            if ($id !== 0 && $session->state['expiry'] > 0) {
                if (strlen($plain) > DataFlow::SEND_LIMIT) {
                    throw new RuntimeException('The MQTT transport did not accept the packet.');
                }
                $stored = 'Sent' . $id;
                $this->frames()->store($stored, $plain);
            }
            $this->sendPacket($session, $packet);
        } catch (RuntimeException $error) {
            if ($stored !== '') {
                $this->frames()->forget($stored);
            }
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

    private function receiveBatch(#[SensitiveParameter] array $data): array
    {
        $buffers = $data['Buffers'] ?? null;
        if (!is_array($buffers) || !array_is_list($buffers) || count($buffers) < 2 || count($buffers) > DataFlow::RECEIVE_BATCH_LIMIT) {
            return ['Close' => true];
        }
        $token = $data['Token'] ?? null;
        $sessionCache = [];
        foreach ($buffers as $index => $wire) {
            if (!is_string($wire) || !in_array(substr($wire, 0, 2), ['30', '31'], true)) {
                return ['Close' => true];
            }
            $reply = $this->receiveTransport(['Event' => 'Frame', 'Token' => $token, 'Buffer' => $wire], $sessionCache);
            if ($reply === []) {
                return [];
            }
            if ($reply !== ['Buffer' => '']) {
                // Let the socket send a pending response before delivering the remaining frames.
                return ['Processed' => $index + 1, ...$reply];
            }
        }
        return ['Processed' => count($buffers)];
    }

    private function receiveTransport(#[SensitiveParameter] array $data, ?array &$sessionCache = null): array
    {
        $message = null;
        $event = $data['Event'];
        $token = $data['Token'] ?? null;
        if (!is_string($token)) {
            return [];
        }
        $reply = $this->locked(function () use ($data, $event, $token, &$message, &$sessionCache): array
        {
            $closing = $token !== '' && $token === $this->GetBuffer('ClosingToken');
            if ($event === 'Tick' && $closing) {
                $graceful = $this->GetBuffer('ClosingGracefully') === '1';
                $this->SetBuffer('ClosingToken', '');
                $this->SetBuffer('ClosingGracefully', '');
                return ['Close' => true, 'Graceful' => $graceful];
            }
            if ($event === 'Disconnect') {
                if ($closing) {
                    return ['Graceful' => $this->GetBuffer('ClosingGracefully') === '1'];
                }
                $session = $this->session();
                return ['Graceful' => $token !== '' && $session->state['phase'] === 'online'
                    && $token === $session->state['token'] && $session->permitsPacketSize(strlen(Packet::NORMAL_DISCONNECT))];
            }
            if ($this->GetBuffer('Configured') !== '1') {
                return [];
            }
            $session = $this->session($sessionCache);
            if ($event === 'Error' || $event === 'Close') {
                if ($token === '' || $session->state['token'] === '' || $session->state['token'] === $token) {
                    if ($session->state['phase'] !== 'reset' || $event === 'Error' || $token === '') {
                        $error = $data['Error'] ?? '';
                        if ($event === 'Close' && $token === '') {
                            $this->reset();
                        } else {
                            $this->suspend($session, 'offline');
                        }
                        $this->report(
                            is_string($error) && in_array($error, [
                                'The TCP connection to the MQTT broker was closed.',
                                'The TCP connection to the MQTT broker could not be opened.',
                                'The TLS connection to the MQTT broker could not be established.',
                                'The MQTT broker did not accept the WebSocket upgrade with the mqtt subprotocol.',
                                'Enter a WebSocket path starting with a slash, such as /mqtt.',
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
                                'The broker sent an invalid MQTT length.',
                                'Following MQTT broker redirections is disabled.',
                                'The MQTT broker did not provide a usable redirect target.',
                                'The MQTT broker redirection was stopped to avoid a loop.'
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
                    $endpoint = $data['Endpoint'] ?? '';
                    return ['Buffer' => bin2hex($this->open($session, $token, (int) ($data['Socket'] ?? 0), is_string($endpoint) ? $endpoint : '')), 'FrameBatch' => true];
                }
                if ($token === '' || $token !== $session->state['token'] || !in_array($session->state['phase'], ['connecting', 'online'], true)) {
                    return ['Close' => true];
                }
                if ($event === 'Tick') {
                    $packet = $this->tick($session);
                    if ($packet !== '') {
                        $this->saveSession($session, $packet);
                    }
                    return ['Buffer' => bin2hex($packet), ...$this->keepAliveTransportOptions($session)];
                }
                if ($event === 'FrameError') {
                    throw match ($data['Reason'] ?? 0) {
                        0x93    => new ProtocolError('Too many MQTT messages are awaiting confirmation.', 0x93),
                        0x95    => new ProtocolError('The MQTT packet exceeds the client limit of 1 MiB.', 0x95),
                        default => new ProtocolError('The broker sent an invalid MQTT length.', 0x81)
                    };
                }
                if ($event === 'Frame' || $event === 'Deliver') {
                    $response = $this->receiveFrame($session, $data['Buffer'] ?? null, $event === 'Deliver', $message);
                    if ($message !== null) {
                        $this->rememberZigbeeBridgeTopic($message);
                        $this->observePublication($message);
                    }
                    return $response;
                }
            } catch (RuntimeException $error) {
                $online = $session->state['phase'] === 'online';
                $this->failed($error, $online);
                if ($error instanceof ProtocolError) {
                    $message = null;
                    $packet = Packet::frame(0xe0, chr($error->getCode()));
                    if (!$online || $session->permitsPacketSize(strlen($packet))) {
                        return ['Close' => true, 'DisconnectPacket' => bin2hex($packet)];
                    }
                }
                return ['Close' => true];
            }
            return [];
        });
        if ($message !== null) {
            $this->deliver($message);
        }
        return $reply;
    }

    private function changeSubscription(string $topic, ?array $row): int
    {
        return $this->locked(function () use ($topic, $row): int
        {
            $session = $this->session();
            try {
                if ($session->state['phase'] !== 'online') {
                    throw new RuntimeException('Connect the MQTT 5 client before changing subscriptions.');
                }
                $runtime = json_decode($this->GetBuffer('RuntimeSubscriptions'), true) ?? [];
                $runtime['filter:' . $topic] = $row;
                $encoded = json_encode($runtime, JSON_THROW_ON_ERROR);
                if (strlen($encoded) > DataFlow::SEND_LIMIT) {
                    throw new RuntimeException('The MQTT send queue is full.');
                }
                $packet = $row === null ? $session->unsubscribe([$topic]) : $session->subscribe([$row]);
                // A fresh session must be able to restore the complete desired set.
                $validation = $this->session();
                $validation->subscribe(array_filter(
                    $this->mergeSubscriptions($runtime),
                    static fn (array $candidate): bool => $validation->subscriptionRestriction($candidate['Topic'], $candidate['SubscriptionIdentifier'] ?? 0) === 0
                ));
                $id = $session->state['identifier'];
                $this->sendPacket($session, $packet);
            } catch (RuntimeException $error) {
                throw new RuntimeException($this->Translate($error->getMessage()), $error->getCode());
            }
            $results = json_decode($this->GetBuffer('SubscriptionConfirmations'), true) ?? [];
            unset($results[$id]);
            $this->SetBuffer('SubscriptionConfirmations', json_encode($results, JSON_THROW_ON_ERROR));
            $this->SetBuffer('RuntimeSubscriptions', $encoded);
            $session->state['runtimeOperations'][$id] = time();
            $this->saveSession($session, $packet);
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'SENDEN', 'MQTT-Abonnement über den Transport geändert.', [
                'PaketID' => $id, 'Aktion' => $row === null ? 'UNSUBSCRIBE' : 'SUBSCRIBE'
            ]);
            return $id;
        });
    }

    private function sendPacket(Session $session, #[SensitiveParameter] string $packet): void
    {
        $accepted = $this->SendDataToParent(json_encode([
            'DataID' => DataFlow::TX, 'Token' => $session->state['token'], 'Buffer' => bin2hex($packet)
        ], JSON_THROW_ON_ERROR));
        if ($accepted !== '1') {
            throw new RuntimeException('The MQTT transport did not accept the packet.');
        }
    }

    private function receiveFrame(Session $session, #[SensitiveParameter] mixed $wire, bool $deferred, ?array &$message): array
    {
        if (!is_string($wire) || !ctype_xdigit($wire) || strlen($wire) % 2 !== 0 || strlen($wire) > 2 * Packet::LIMIT) {
            throw new ProtocolError('The broker returned an unexpected MQTT 5 packet.', 0x81);
        }
        $bytes = hex2bin($wire);
        $buffer = $bytes;
        $frame = Packet::takeFrame($buffer);
        if ($frame === null || $buffer !== '') {
            throw new ProtocolError('The broker returned an unexpected MQTT 5 packet.', 0x81);
        }
        $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'MQTT-Paket vom I/O empfangen.', [
            'Quelle' => 'MQTT 5 Socket', 'Pakettyp' => $this->packetType($frame[0])
        ]);
        if ($deferred) {
            [, $message] = Session::readPublication(...$frame);
            return ['Received' => true];
        }
        $before = ($frame[0] === 0x30 || $frame[0] === 0x31) && $session->state['phase'] === 'online' ? clone $session : null;
        $password = $frame[0] === 0xf0 && isset($session->state['authentication']) ? $this->ReadPropertyString('Password') : null;
        $event = $session->receive($frame[0], $frame[1], $password);
        if (isset($event['redirect'])) {
            $online = $session->state['phase'] === 'online';
            $this->suspend($session, 'reset');
            $this->report('The MQTT broker requested a redirection.', IS_INACTIVE, $event['redirect']['Reason'], $online);
            return ['Close' => true, 'Redirect' => $event['redirect']];
        }
        if (isset($event['connected'])) {
            $event['reply'] = $this->establish($session, $event['resumed'] ?? false);
        }
        if ($session->state['phase'] === 'connecting') {
            $reply = $event['reply'];
            $this->saveSession($session, $reply);
            return ['Buffer' => bin2hex($reply)];
        }
        if (isset($event['reauthenticated'])) {
            $this->report('MQTT 5 re-authentication succeeded.', IS_ACTIVE);
        }
        if (isset($event['subscriptions'])) {
            $id = $event['subscriptionId'];
            $runtime = isset($session->state['runtimeOperations'][$id]);
            if ($runtime) {
                unset($session->state['runtimeOperations'][$id]);
                $results = json_decode($this->GetBuffer('SubscriptionConfirmations'), true) ?? [];
                $results[$id] = ['PacketId' => $id, 'Operation' => $event['operation'], ...$event['subscriptions'][0]];
                $this->SetBuffer('SubscriptionConfirmations', json_encode(array_slice($results, -64, null, true), JSON_THROW_ON_ERROR));
            }
            $reasons = array_column($event['subscriptions'], 'ReasonCode');
            $rejected = max($reasons) >= 0x80;
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, $rejected ? 'FEHLER' : 'EMPFANG', $rejected
                ? 'Der Broker hat Abonnements abgelehnt.'
                : 'Der Broker hat die Abonnements bestätigt.', ['MQTTGrundcodes' => array_count_values($reasons)]);
            $results = $event['subscriptions'];
            if (!$runtime && $event['operation'] === 'subscribe' && isset($session->state['configuredSubscriptionResults'])) {
                $results = [...$session->state['configuredSubscriptionResults'], ...$results];
                $session->state['configuredSubscriptionResults'] = $results;
                if (array_diff_key($session->state['subscribe'], $session->state['runtimeOperations']) === []) {
                    unset($session->state['configuredSubscriptionResults']);
                }
            }
            $results = [...($session->state['unsupportedSubscriptions'] ?? []), ...$results];
            $this->DebugFlowWriteValue('SubscriptionsResult', json_encode($results, JSON_THROW_ON_ERROR), __FUNCTION__, __LINE__, false);
        }
        if (isset($event['publication'])) {
            if (isset($event['confirmation'])) {
                $this->storePublishResults('PublishConfirmations', [$event['confirmation'] => $event['publication']]);
            }
            $reason = $event['publication']['ReasonCode'];
            $this->frames()->forget('Sent' . $event['publication']['PacketId']);
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, $reason < 0x80 ? 'EMPFANG' : 'FEHLER', $reason < 0x80
                ? 'Der Broker hat die Veröffentlichung bestätigt.'
                : 'Der Broker hat die Veröffentlichung abgelehnt.', ['PaketID' => $event['publication']['PacketId'], 'MQTTGrundcode' => $reason]);
            $this->DebugFlowWriteValue('PublicationResult', json_encode($event['publication'], JSON_THROW_ON_ERROR), __FUNCTION__, __LINE__, false);
        }
        $message = $event['message'] ?? null;
        $response = isset($event['connected']) ? ['Connected' => true, ...$this->keepAliveTransportOptions($session)] : [];
        $persistent = $session->state['cacheIncoming'] ?? $session->state['expiry'] > 0;
        if (isset($event['hold']) && !$event['duplicate']) {
            if (isset($event['resolvedTopic'])) {
                $frames = $this->frames();
                $frames->prepare();
                $frames->store('Resolved' . $event['hold'], Packet::field($event['resolvedTopic'], true) . $bytes);
            } elseif ($persistent) {
                $this->frames()->store('Received' . $event['hold'], $bytes);
            } else {
                $response['Hold'] = $event['hold'];
            }
        }
        if (isset($event['release'])) {
            $resolved = $event['resolvedTopicCached'] ?? false;
            if ($persistent || $resolved) {
                $key = ($resolved ? 'Resolved' : 'Received') . $event['release'];
                if ($event['deliver']) {
                    $stored = $this->frames()->read($key, $resolved ? Packet::LIMIT + 65537 : Packet::LIMIT);
                    $topic = null;
                    if ($resolved && $stored !== '') {
                        $cached = new Packet($stored);
                        $topic = $cached->readField(true);
                        $stored = $cached->rest();
                    }
                    $publication = Packet::takeFrame($stored);
                    if ($publication === null) {
                        $this->reset('reset');
                        throw new RuntimeException('The buffered MQTT publication is unavailable.');
                    }
                    [, $message] = Session::readPublication(...$publication);
                    if ($topic !== null) {
                        $message['Topic'] = $topic;
                    }
                }
                $this->frames()->forget($key);
            } else {
                $response['Release'] = $event['release'];
                $response['Deliver'] = $event['deliver'];
            }
        }
        $packet = $this->replay($session, $event['reply'] ?? '');
        if ($before === null || $packet !== '' || $session->upgradedKeepAlive || $before->state !== $session->state
            || $before->incomingAliases !== $session->incomingAliases || $before->outgoingAliases !== $session->outgoingAliases) {
            $this->saveSession($session, $packet);
        }
        return ['Buffer' => bin2hex($packet), ...$response];
    }

    private function open(Session $session, string $token, int $socket, string $endpoint): string
    {
        $this->SetBuffer('ClosingToken', '');
        $this->SetBuffer('ClosingGracefully', '');
        $this->SetBuffer('SubscriptionConfirmations', '');
        $resume = ($session->state['expiry'] ?? 0) > 0
            && ($session->state['socket'] ?? 0) === $socket
            && ($session->state['endpoint'] ?? '') === $endpoint && !$this->sessionExpired($session);
        if (!$resume) {
            $this->reset();
            $session = $this->session();
        }
        $session->state['phase'] = 'connecting';
        $session->state['token'] = $token;
        $session->state['socket'] = $socket;
        $session->state['endpoint'] = $endpoint;
        $session->state['pendingPings'] = [];
        $session->state['keepAlive'] = self::KEEP_ALIVE;
        $session->state['limits'] = [];
        $session->state['receiveTopicAliasMaximum'] = $this->ReadPropertyInteger('ReceiveTopicAliasMaximum');
        $session->incomingAliases = [];
        $session->outgoingAliases = [];
        $authentication = $this->authenticationExchange();
        $session->state['enhancedAuthentication'] = $authentication !== null;
        $session->state['authentication'] = $authentication;
        $packet = $this->connectPacket($resume, $authentication);
        $this->saveSession($session, $packet);
        return $packet;
    }

    private function establish(Session $session, bool $resumed): string
    {
        $expiry = $session->state['limits']['SessionExpiryInterval'] ?? $this->ReadPropertyInteger('SessionExpiryInterval');
        // Auf 32-Bit-PHP können MQTT-Intervalle oberhalb PHP_INT_MAX negativ sein.
        if ($expiry < 0) {
            $expiry += self::SESSION_EXPIRY_NEVER + 1;
        }
        if ($expiry > 0) {
            $this->frames()->prepare();
        }
        // Bereits gespeicherte eingehende Pakete bleiben bei einer fortgesetzten Sitzung auch mit neuem Ablaufwert null im Cache.
        $session->state['cacheIncoming'] = $expiry > 0 || ($resumed && $session->state['expiry'] > 0);
        $subscribing = $session->state['subscribe'] !== [] || ($session->state['runtimeOperations'] ?? []) !== []
            || ($session->state['unsupportedSubscriptions'] ?? []) !== [];
        $removing = array_merge(...array_values($session->state['unsubscribe'] ?? []));
        if ($resumed) {
            // Ein Zeitstempel von 0 kennzeichnet Pakete, die auf dem neuen Transport noch ausstehen.
            foreach ($session->state['outgoing'] as &$publication) {
                $publication['since'] = 0;
            }
            unset($publication);
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'EMPFANG', 'Der Broker hat die bisherige MQTT-Sitzung fortgesetzt.');
        } else {
            $this->discard($session);
            $session->state['incoming'] = [];
            $session->state['outgoing'] = [];
            $session->state['identifier'] = 0;
            $this->DebugFlowWriteValue('SubscriptionsResult', '', __FUNCTION__, __LINE__);
        }
        $session->state['subscribe'] = [];
        $session->state['unsubscribe'] = [];
        $session->state['runtimeOperations'] = [];
        unset($session->state['configuredSubscriptionResults']);
        $session->state['closedAt'] = 0;
        $session->state['expiry'] = $expiry;
        $this->saveSession($session, '');
        $this->report('Connected to the broker via MQTT 5.', IS_ACTIVE);
        $runtime = json_decode($this->GetBuffer('RuntimeSubscriptions'), true) ?? [];
        $reply = !$resumed || $subscribing ? $this->restoreSubscriptions($session, $this->mergeSubscriptions($runtime), $resumed) : '';
        if ($resumed && $removing !== []) {
            $removed = array_values(array_unique(array_filter($removing, static fn (string $topic): bool => $runtime['filter:' . $topic] === null)));
            $reply .= $session->unsubscribe($removed);
        }
        if (strlen($reply) > Packet::LIMIT) {
            throw new RuntimeException('The MQTT send queue is full.');
        }
        return $reply;
    }

    private function restoreSubscriptions(Session $session, array $subscriptions, bool $resumed): string
    {
        $supported = [];
        $unsupported = [];
        foreach ($subscriptions as $row) {
            $reason = $session->subscriptionRestriction($row['Topic'], $row['SubscriptionIdentifier'] ?? 0);
            if ($reason === 0) {
                $supported[] = $row;
            } else {
                $unsupported[] = ['Topic' => $row['Topic'], 'ReasonCode' => $reason];
            }
        }
        if ($unsupported !== [] || ($session->state['unsupportedSubscriptions'] ?? []) !== []) {
            $this->DebugFlowWriteValue('SubscriptionsResult', json_encode($unsupported, JSON_THROW_ON_ERROR), __FUNCTION__, __LINE__, false);
        }
        if ($unsupported !== []) {
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'FEHLER', 'Abonnements wegen fehlender Broker-Fähigkeiten ausgelassen.', [
                'MQTTGrundcodes' => array_count_values(array_column($unsupported, 'ReasonCode'))
            ]);
        }
        $session->state['unsupportedSubscriptions'] = $unsupported;
        $packets = $session->subscribe($supported, $resumed);
        if (count($session->state['subscribe']) > 1) {
            $session->state['configuredSubscriptionResults'] = [];
        }
        return $packets;
    }

    private function replay(Session $session, string $reply): string
    {
        $publications = $session->state['outgoing'];
        $pending = array_filter($publications, static fn (array $publication): bool => $publication['since'] === 0);
        $releases = array_filter($pending, static fn (array $publication): bool => $publication['expected'] === 'PUBCOMP');
        $quota = ($session->state['limits']['ReceiveMaximum'] ?? 65535) - (count($publications) - count($pending));
        foreach ($releases + $pending as $id => $publication) {
            $release = $publication['expected'] === 'PUBCOMP';
            if (!$release && $quota <= 0) {
                continue;
            }
            $packet = $release ? Packet::frame(0x62, pack('n', $id)) : $this->frames()->read('Sent' . $id);
            $header = $packet === '' ? 0 : ord($packet[0]);
            $limits = $session->state['limits'];
            if ($packet === '' || !$session->permitsPacketSize(strlen($packet))
                || (!$release && ((($header >> 1) & 3) > ($limits['MaximumQoS'] ?? 2)
                || (($header & 1) !== 0 && ($limits['RetainAvailable'] ?? 1) === 0)))) {
                $this->reset('reset');
                throw new RuntimeException('The current broker limits prevent resuming a pending MQTT publication.');
            }
            if (strlen($reply) + strlen($packet) > DataFlow::SEND_LIMIT) {
                break;
            }
            if (!$release) {
                $packet[0] = chr($header | 8);
                $quota--;
            }
            $reply .= $packet;
            $session->state['outgoing'][$id]['since'] = time();
        }
        return $reply;
    }

    private function frames(): SessionFrames
    {
        return new SessionFrames(IPS_GetKernelDir(), $this->InstanceID);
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
        $json = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->debugMqtt('EMPFANG', $json);
        if ($this->shouldUpdateLastMessage($message['Topic'])) {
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
        }
        // The MQTT 5 data flow adds only DataID to the same JSON object used by debug and LastMessage.
        $this->SendDataToChildren(substr_replace($json, '"DataID":"' . self::MESSAGE_RX . '",', 1, 0));
        $this->SendDataToChildren(json_encode([
            'DataID'  => DataFlow::NATIVE_RX, 'PacketType' => 3, 'Topic' => $message['Topic'],
            'Payload' => $message['PayloadHex'] ?? bin2hex($payload), 'QualityOfService' => $message['QoS'], 'Retain' => $message['Retain']
        ], JSON_THROW_ON_ERROR));
    }

    private function shouldUpdateLastMessage(string $topic): bool
    {
        if (!$this->ReadPropertyBoolean('UpdateLastMessage')) {
            return false;
        }
        $filter = $this->ReadPropertyString('LastMessageTopicFilter');
        return $filter === '' || Packet::matchesTopicFilter($topic, $filter);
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

    private function debugMqtt(string $event, #[SensitiveParameter] array|string $message): void
    {
        try {
            $json = is_string($message) ? $message : json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $bytes = strlen($json);
            $id = uniqid('mqtt-');
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, $event, 'MQTT-Anwendungsnachricht im Debugkanal ausgegeben.', [
                'Nachrichtenkennung' => $id, 'NachrichtBytes' => $bytes
            ]);
            $prefix = sprintf('%s | %s | %s:%d | MQTT-Daten %s ', static::class, $event, __FUNCTION__, __LINE__, $id);
            if ($bytes <= 16 * 1024) {
                $this->SendDebug($prefix . '0/' . $bytes, $json, 0);
                return;
            }
            for ($offset = 0; $offset < $bytes; $offset += strlen($part)) {
                $part = mb_strcut($json, $offset, 16 * 1024, 'UTF-8');
                $this->SendDebug($prefix . $offset . '/' . $bytes, $part, 0);
            }
        } catch (Throwable) {
            // Ein Ausfall des Debugkanals darf die Nachrichtenzustellung nicht unterbrechen.
        }
    }

    private function tick(Session $session): string
    {
        $state = $session->state;
        $now = time();
        if (isset($state['authentication']) && $now - $state['authentication']['started'] >= self::TIMEOUT) {
            throw new ProtocolError('The broker did not complete MQTT 5 authentication in time.', 0x80);
        }
        if ($state['phase'] === 'connecting' && $now - $state['lastSent'] >= self::TIMEOUT) {
            throw new RuntimeException('The TCP port is reachable, but the broker did not answer the MQTT 5 connection.');
        }
        if ($state['phase'] !== 'online') {
            return '';
        }
        $monotonicNow = hrtime(true) / 1e9;
        $oldestPing = $state['pendingPings'][0] ?? null;
        if ($oldestPing !== null && $monotonicNow - $oldestPing >= self::TIMEOUT) {
            throw new RuntimeException('The broker did not answer the MQTT keepalive.');
        }
        foreach ($state['runtimeOperations'] ?? [] as $since) {
            if ($now - $since >= self::TIMEOUT) {
                throw new RuntimeException('The broker did not confirm an MQTT subscription change.');
            }
        }
        foreach ($state['outgoing'] as $publication) {
            if ($publication['since'] > 0 && $now - $publication['since'] >= self::TIMEOUT) {
                throw new RuntimeException('The broker did not confirm an MQTT publication.');
            }
        }
        // Account for the transport polling interval before the broker's deadline.
        $idle = $monotonicNow - ($state['lastSentAt'] ?? 0);
        $sendAfter = $state['keepAlive'] === 1 ? 0.6 : $state['keepAlive'] - 1.2;
        if ($state['keepAlive'] > 0 && $idle >= $sendAfter) {
            $packet = $session->outgoing(0xc0);
            $session->state['pendingPings'][] = $monotonicNow;
            return $this->replay($session, $packet);
        }
        return $this->replay($session, '');
    }

    private function keepAliveTransportOptions(Session $session): array
    {
        return $session->state['phase'] === 'online' && $session->state['keepAlive'] === 1
            ? ['FastKeepAlive' => true] : [];
    }

    private function authenticationExchange(): ?array
    {
        return match ($this->ReadPropertyString('AuthenticationMethod')) {
            ''                  => null,
            ScramSha256::METHOD => ScramSha256::start($this->ReadPropertyString('Username'), $this->ReadPropertyString('Password')),
            default             => throw new RuntimeException('Select a supported MQTT 5 authentication method.')
        };
    }

    private function connectPacket(bool $resume = false, #[SensitiveParameter] ?array $authentication = null): string
    {
        $id = $this->ReadPropertyString('ClientID');
        if ($id === '') {
            $id = 'symcon-' . substr(hash('sha256', gethostname() . ':' . IPS_GetKernelDir() . ':' . $this->InstanceID), 0, 16);
        }
        $expiry = $this->ReadPropertyInteger('SessionExpiryInterval');
        if ($expiry < 0 || $expiry > 2147483647) {
            throw new RuntimeException('Enter an MQTT session expiry interval between 0 and 2147483647 seconds.');
        }
        $will = $this->ReadPropertyBoolean('WillEnabled') ? [
            'topic'      => $this->ReadPropertyString('WillTopic'),
            'payload'    => $this->ReadPropertyString('WillPayload'),
            'qos'        => $this->ReadPropertyInteger('WillQoS'),
            'retain'     => $this->ReadPropertyBoolean('WillRetain'),
            'delay'      => $this->ReadPropertyInteger('WillDelay'),
            'properties' => $this->willProperties()
        ] : null;
        return Packet::connect(
            $id,
            $this->ReadPropertyString('Username'),
            $authentication === null ? $this->ReadPropertyString('Password') : '',
            self::KEEP_ALIVE,
            $expiry,
            $resume,
            $will,
            $this->ReadPropertyInteger('ReceiveTopicAliasMaximum'),
            $authentication === null ? null : ['method' => ScramSha256::METHOD, 'data' => ScramSha256::firstMessage($authentication)]
        );
    }

    private function willProperties(): array
    {
        $properties = [];
        $format = $this->ReadPropertyInteger('WillPayloadFormat');
        if ($format !== -1) {
            $properties['PayloadFormatIndicator'] = $format;
        }
        $expiry = trim($this->ReadPropertyString('WillMessageExpiry'));
        if ($expiry !== '') {
            if (!ctype_digit($expiry) || (float) $expiry > Packet::UNSIGNED_LONG_MAX) {
                throw new RuntimeException('Enter the Will message expiry as seconds between 0 and 4294967295, or leave it empty.');
            }
            $seconds = (float) $expiry;
            $properties['MessageExpiryInterval'] = $seconds <= PHP_INT_MAX ? (int) $seconds : $seconds;
        }
        foreach (['ContentType', 'ResponseTopic'] as $name) {
            $value = $this->ReadPropertyString('Will' . $name);
            if ($value !== '') {
                $properties[$name] = $value;
            }
        }
        $correlation = trim($this->ReadPropertyString('WillCorrelationData'));
        if ($correlation !== '') {
            if (strlen($correlation) > 2 * 65535 || strlen($correlation) % 2 !== 0 || !ctype_xdigit($correlation)) {
                throw new RuntimeException('Enter the Will correlation data as hexadecimal bytes.');
            }
            $properties['CorrelationData'] = base64_encode(hex2bin($correlation));
        }
        $rows = json_decode($this->ReadPropertyString('WillUserProperties'), true);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Enter MQTT user properties as a list of name and value pairs.');
        }
        foreach ($rows as $row) {
            if (!is_string($row['Name'] ?? null) || !is_string($row['Value'] ?? null)) {
                throw new RuntimeException('Enter MQTT user properties as a list of name and value pairs.');
            }
            $properties['UserProperties'][] = [$row['Name'], $row['Value']];
        }
        return $properties;
    }

    private function subscriptions(): array
    {
        $rows = json_decode($this->ReadPropertyString('Subscriptions'), true);
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Enter a valid subscription topic filter and QoS.');
        }
        return $rows;
    }

    private function mergeSubscriptions(array $runtime): array
    {
        $rows = [];
        foreach ($this->subscriptions() as $row) {
            $rows['filter:' . $row['Topic']] = $row;
        }
        return array_values(array_filter(array_replace($rows, $runtime), static fn (?array $row): bool => $row !== null));
    }

    private function saveSession(Session $session, string $packet): void
    {
        if ($packet !== '') {
            $session->state['lastSent'] = time();
            $session->state['lastSentAt'] = hrtime(true) / 1e9;
        }
        $this->SetBuffer('Session', json_encode($session->state, JSON_THROW_ON_ERROR));
        // Separate connection buffers keep even maximum-length topics within the Symcon buffer size.
        foreach (['IncomingTopicAliases' => $session->incomingAliases, 'OutgoingTopicAliases' => $session->outgoingAliases] as $name => $aliases) {
            $encoded = $aliases === [] ? '' : json_encode(array_map('base64_encode', $aliases), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($encoded !== $this->GetBuffer($name)) {
                $this->SetBuffer($name, $encoded);
            }
        }
    }

    private function packetType(int $header): string
    {
        return match ($header >> 4) {
            1       => 'CONNECT', 2 => 'CONNACK', 3 => 'PUBLISH', 4 => 'PUBACK', 5 => 'PUBREC', 6 => 'PUBREL', 7 => 'PUBCOMP',
            8       => 'SUBSCRIBE', 9 => 'SUBACK', 10 => 'UNSUBSCRIBE', 11 => 'UNSUBACK', 12 => 'PINGREQ', 13 => 'PINGRESP', 14 => 'DISCONNECT', 15 => 'AUTH',
            default => 'Unbekannt'
        };
    }

    private function session(?array &$cache = null): Session
    {
        $buffers = [$this->GetBuffer('Session'), $this->GetBuffer('IncomingTopicAliases'), $this->GetBuffer('OutgoingTopicAliases')];
        // Child callbacks can change the session between two deliveries.
        if ($cache !== null && ($cache['buffers'] ?? null) === $buffers) {
            return clone $cache['session'];
        }
        [$state, $incomingAliases, $outgoingAliases] = $buffers;
        $session = new Session(json_decode($state, true) ?? [
            'phase'      => 'offline', 'lastSent' => 0, 'pendingPings' => [], 'keepAlive' => self::KEEP_ALIVE,
            'identifier' => 0, 'limits' => [], 'subscribe' => [], 'incoming' => [], 'outgoing' => [], 'token' => ''
        ], $this->decodeAliases($incomingAliases), $this->decodeAliases($outgoingAliases));
        if ($cache !== null) {
            $cache = ['buffers' => $buffers, 'session' => clone $session];
        }
        return $session;
    }

    private function decodeAliases(string $json): array
    {
        return array_map('base64_decode', json_decode($json, true) ?? []);
    }

    private function sessionExpired(Session $session): bool
    {
        $closedAt = $session->state['closedAt'] ?? 0;
        return $closedAt > 0 && $session->state['expiry'] < self::SESSION_EXPIRY_NEVER && microtime(true) - $closedAt >= $session->state['expiry'];
    }

    private function suspend(Session $session, string $phase): void
    {
        if (($session->state['expiry'] ?? 0) <= 0 || $this->sessionExpired($session)) {
            $this->reset($phase);
            return;
        }
        if (($session->state['closedAt'] ?? 0) === 0) {
            $session->state['closedAt'] = microtime(true);
        }
        $session->state['phase'] = $phase;
        $session->state['token'] = '';
        unset($session->state['authentication']);
        $session->incomingAliases = [];
        $session->outgoingAliases = [];
        $this->saveSession($session, '');
    }

    private function discard(Session $session): void
    {
        $aborted = [];
        $frames = $this->frames();
        foreach ($session->state['outgoing'] as $id => $publication) {
            $frames->forget('Sent' . $id);
            if (isset($publication['confirmation'])) {
                $aborted[$publication['confirmation']] = ['PacketId' => $id];
            }
        }
        foreach ($session->state['incoming'] as $id => $state) {
            $frames->forget(($state === 'resolved' ? 'Resolved' : 'Received') . $id);
        }
        if ($aborted !== []) {
            $this->storePublishResults('AbortedPublications', $aborted);
            $this->DebugFlowEvent(__FUNCTION__, __LINE__, 'AKTION', 'Ausstehende MQTT-Sendungen durch das Sitzungsende abgebrochen.', [
                'Anzahl' => count($aborted)
            ]);
        }
        $this->SetBuffer('ZigbeeBridgeTopics', '');
        $this->SetBuffer('ObservedMessages', '');
    }

    private function reset(string $phase = 'offline'): void
    {
        $this->discard($this->session());
        $this->SetBuffer('Session', '');
        $session = $this->session();
        $session->state['phase'] = $phase;
        $session->incomingAliases = [];
        $session->outgoingAliases = [];
        $this->saveSession($session, '');
    }

    private function failed(RuntimeException $error, bool $interrupted): void
    {
        $this->debugFailure(__FUNCTION__, __LINE__, $error, 'Die MQTT-Verbindung wird geschlossen.');
        if ($error->getMessage() === 'The broker closed the MQTT 5 session.' && $error->getCode() === 0x8e) {
            $this->reset('reset');
        } else {
            $this->suspend($this->session(), 'reset');
        }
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
