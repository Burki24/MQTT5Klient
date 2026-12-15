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
    check($read('two') === [], 'Offline clients must not expose stale data.');
    $transport('Open');
    check($transport('Frame', "\x20\x03\x01\0\0") === '' && count($read('two')) === 1, 'A resumed session keeps observations without subscribing.');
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
}
