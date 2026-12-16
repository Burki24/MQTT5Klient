<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Mqtt5\DataFlow;
use Burki24\MosquittoBroker\Mqtt5\Packet;

function checkTopicObservers(): void
{
    $create = static function (): array
    {
        $definition = IPS\ModuleLoader::getModule('{716F9DC4-D5C0-4EA9-9160-48284EF1B719}');
        $definition['Class'] = Mqtt5DebugTestClient::class;
        $id = IPS\ObjectManager::registerObject(1);
        IPS\InstanceManager::createInstance($id, $definition);
        $client = IPS\InstanceManager::getInstanceInterface($id);
        IPS_SetProperty($id, 'Enabled', true);
        IPS_SetProperty($id, 'Subscriptions', '[]');
        IPS_SetProperty($id, 'SessionExpiryInterval', 60);
        $client->ApplyChanges();
        $transport = static function (string $event, string $wire = '', string $token = 'test') use ($client): string
        {
            $reply = $client->ReceiveData(json_encode([
                'DataID' => DataFlow::RX, 'Event' => $event, 'Token' => $token, 'Socket' => 10001, 'Buffer' => bin2hex($wire)
            ], JSON_THROW_ON_ERROR));
            return hex2bin(json_decode($reply, true)['Buffer'] ?? '');
        };
        $transport('Open');
        check($transport('Frame', "\x20\x03\0\0\0") === '', 'An empty subscription list must not subscribe.');
        return [$client, $transport];
    };

    [$client, $transport] = $create();
    [$other] = $create();
    $publish = static function (string $topic, string $payload, string $props = "\0") use ($transport): void
    {
        $transport('Frame', Packet::frame(0x31, Packet::field($topic, true) . $props . $payload));
    };
    $read = static fn (string $name): array => $client->GetObservedMessages($name);
    $publish('room/a', 'before');
    check($client->RegisterTopicObserver('seed', 'warm/#'), 'A cache needs an active observer.');
    $publish('warm/a', "a\0b");
    $publish('warm/b', 'another');
    check($client->RegisterTopicObserver('late', '+/a'), 'Late readers must register independently.');
    check($client->GetObservedMessages('late') === [], 'Normal readers must still start at registration.');
    check($client->GetTopicObserverSnapshot('late') === [
        ['Topic' => 'warm/a', 'PayloadHex' => '610062', 'QoS' => 0, 'Retain' => true, 'ExpiresAt' => 0]
    ], 'A snapshot must include only previously observed messages matching the reader filter.');
    check($client->GetTopicObserverSnapshot('missing') === [] && $other->GetTopicObserverSnapshot('late') === [], 'Snapshots must be scoped to a registered local reader.');
    check($client->GetObservedMessages('late') === [], 'Reading a snapshot must not change the ordinary observer history.');
    $publish('warm/a', 'new');
    check($client->GetTopicObserverSnapshot('late') === $read('late'), 'One topic must appear only once with the latest payload.');
    $publish('warm/a', 'expired', "\x05\x02\0\0\0\0");
    check($client->GetTopicObserverSnapshot('late') === [], 'Expired messages must not reappear through a snapshot.');
    check(
        $client->RegisterTopicObserver('late', 'warm/b') && count($client->GetTopicObserverSnapshot('late')) === 1,
        'A changed filter must match existing observations without inheriting the old selection.'
    );
    $client->UnregisterTopicObserver('late');
    check($client->GetTopicObserverSnapshot('late') === [], 'Unregistered readers must not see the remaining samples.');
    $client->UnregisterTopicObserver('seed');
    check($client->outbound === [], 'Reading an observer snapshot must not contact the broker.');
    foreach (['', 'a/#/b', 'a/b+', '$share//x', "t\0", "\xff", str_repeat('x', 65536)] as $invalid) {
        check(!$client->RegisterTopicObserver('one', $invalid), 'Invalid topic filters must fail locally.');
    }
    check(!$client->RegisterTopicObserver('', '#'), 'Observers need a stable name.');
    check($client->RegisterTopicObserver('one', 'room/+') && $client->RegisterTopicObserver('two', '$share/group/room/#'), 'Valid filters must register.');
    check($client->RegisterTopicObserver('wild', '#') && $client->RegisterTopicObserver('system', '$SYS/#'), 'System topics require an explicit root.');
    check($read('one') === [] && $client->outbound === [], 'Registration must neither replay old data nor contact the broker.');
    $before = count($client->notifications);
    $publish('room/a', "\0\xff");
    $publish('room/a', "\0\xff");
    $publish('room/a/b', 'hello');
    $publish('$SYS/load', '1');
    check(count($client->notifications) === $before + 8, 'Both child formats must receive every frame, including duplicates.');
    check($read('one') === [['Topic' => 'room/a', 'PayloadHex' => '00ff', 'QoS' => 0, 'Retain' => true, 'ExpiresAt' => 0]], 'Binary data must survive unchanged.');
    check(count($read('two')) === 2 && count($read('wild')) === 2 && count($read('system')) === 1, 'Shared filters and $ topics must match correctly.');
    check($other->RegisterTopicObserver('one', '#') && $other->GetObservedMessages('one') === [], 'Instances must not share observations.');
    check($client->RegisterTopicObserver('one', 'room/+') && count($read('one')) === 1, 'Repeated registration must keep the last sample.');
    check($client->RegisterTopicObserver('one', 'room/a/b') && $read('one') === [], 'Replacing a filter starts a fresh observation.');
    check($client->UnregisterTopicObserver('one') && !$client->UnregisterTopicObserver('one') && count($read('two')) === 2, 'Removing a filter must preserve other readers.');
    $publish('room/a', '');
    check($read('two')[1]['PayloadHex'] === '', 'Empty payloads must be available to the consuming application.');
    $publish('room/a', 'expired', "\x05\x02\0\0\0\0");
    check(count($read('two')) === 1, 'Zero expiry must invalidate the previous value.');
    $publish('room/a', 'fresh', "\x05\x02\0\0\0\x01");
    check($read('two')[1]['ExpiresAt'] >= time(), 'A positive expiry must have a deadline.');
    usleep(1010000);
    check(count($read('two')) === 1, 'A read must exclude messages that expired without further traffic.');
    $publish('room/a/b', str_repeat('x', 131072));
    check($read('two') === [] && strlen($client->notifications[array_key_last($client->notifications)]['Payload']) === 262144, 'Large values must invalidate old samples and reach the child.');
    check($client->outbound === [], 'Local observers must never send MQTT commands.');

    $special = "room/µ\n\"a\\b";
    $publish($special, 'first');
    $publish($special . 'more', 'another');
    $publish($special, "a\0b");
    check(array_column($read('two'), 'Topic') === [$special . 'more', $special]
        && $read('two')[1]['PayloadHex'] === '610062', 'Escaped topic names and common prefixes must remain distinct.');
    $publish($special, '', "\x05\x02\0\0\0\0");
    $publish($special . 'more', '', "\x05\x02\0\0\0\0");
    check($read('two') === [], 'Expiry must remove the exact escaped topic.');

    $qos1 = Packet::frame(0x32, Packet::field('room/q1', true) . "\0\x07\0abc");
    check($transport('Frame', $qos1) === "\x40\x02\0\x07" && $read('two')[0]['QoS'] === 1, 'QoS 1 must be observed and acknowledged once.');
    $qos2 = Packet::frame(0x34, Packet::field('room/q2', true) . "\0\x08\0xyz");
    check($transport('Frame', $qos2) === "\x50\x02\0\x08" && count($read('two')) === 1, 'QoS 2 must wait for PUBREL.');
    $transport('Close');
    check($read('two') === [] && $client->GetTopicObserverSnapshot('two') === [], 'Offline clients must not expose stale data.');
    $transport('Open');
    check($transport('Frame', "\x20\x03\x01\0\0") === '' && count($read('two')) === 1, 'A resumed session keeps observations without subscribing.');
    check($client->GetTopicObserverSnapshot('two') === $read('two'), 'A resumed session must expose the same live messages in the snapshot.');
    $before = count($client->notifications);
    $transport('Frame', "\x62\x02\0\x08");
    $transport('Frame', "\x62\x02\0\x08");
    check($read('two')[1]['QoS'] === 2 && count($client->notifications) === $before + 2, 'QoS 2 must be delivered once after resume.');
    $transport('Open');
    $transport('Frame', "\x20\x03\0\0\0");
    check($read('two') === [], 'A clean session must clear observations.');
    for ($i = 0; $i < 260; ++$i) {
        $publish('room/' . $i, 'sample');
    }
    check(count($read('two')) === 256 && $read('two')[0]['Topic'] === 'room/4', 'The oldest samples must be evicted.');
    for ($i = 0; $i < 8; ++$i) {
        $publish('room/' . $i, str_repeat('x', 20000));
    }
    $buffer = new ReflectionMethod(IPSModuleStrict::class, 'GetBuffer');
    check(strlen($buffer->invoke($client, 'ObservedMessages')) <= 131072 && array_column($read('two'), 'Topic')[count($read('two')) - 1] === 'room/7', 'Byte limits must preserve the latest sample.');
    for ($i = 0; $i < 13; ++$i) {
        check($client->RegisterTopicObserver('extra' . $i, '+'), 'The observer budget should allow 16 named filters.');
    }
    check(!$client->RegisterTopicObserver('overflow', '#') && $client->outbound === [], 'A full observer registry must reject new names without side effects.');
    check($client->RegisterTopicObserver('wild', 'other/#'), 'The public filters must not include compatibility traffic in this test.');
    $unrelated = $read('two');
    $longState = json_encode(['state' => 'online', 'extra' => str_repeat('x', 940)], JSON_THROW_ON_ERROR);
    for ($i = 1; $i <= 257; ++$i) {
        $publish($i . '/bridge/state', $longState);
    }
    check($client->GetZigbeeBridgeTopics() === array_map('strval', range(2, 257)), 'All 256 legacy slots remain available even with long payloads and a full observer registry.');
    check($unrelated !== [] && $read('two') === $unrelated, 'Compatibility traffic must not evict unrelated public observations.');
    $publish('2/bridge/state', 'invalid');
    $publish('3/bridge/state', '{"state":"offline"}');
    $publish('4/bridge/state', '');
    $publish('5/bridge/state', $longState, "\x05\x02\0\0\0\0");
    check($client->GetZigbeeBridgeTopics() === ['2', ...array_map('strval', range(6, 257))], 'Invalid, offline, empty and expired payloads retain the legacy contract.');
    check($client->outbound === [], 'The compatibility adapter must never change subscriptions.');
}
