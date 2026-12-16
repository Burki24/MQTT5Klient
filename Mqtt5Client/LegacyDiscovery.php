<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

/** Übergangsadapter für veröffentlichte 1.x-Aufrufer ohne eigene Registrierung. */
trait LegacyDiscovery
{
    // Getrenntes Budget für bis zu 256 bisher zulässige Topics und Nutzdaten von je 1024 Bytes.
    private const LEGACY_OBSERVATION_BYTES = 896 * 1024;

    /** @deprecated Neue Anwendungen registrieren einen Filter und lesen GetTopicObserverSnapshot(). */
    public function GetZigbeeBridgeTopics(): array
    {
        return $this->locked(function (): array
        {
            if ($this->session()->state['phase'] !== 'online') {
                return [];
            }
            $topics = [];
            foreach ($this->observedEntries('LegacyObservations') as $entry) {
                $topics[] = strstr($entry['Topic'], '/', true);
            }
            return $topics;
        });
    }

    /** Alte Aufrufer erwarten gültige Statusmeldungen schon vor dem ersten Aufruf. */
    private function observeLegacyPublication(#[\SensitiveParameter] array $message): void
    {
        $topic = $message['Topic'];
        if (strlen($topic) > 1024 || preg_match('~^[^/]+/bridge/state$~D', $topic) !== 1) {
            return;
        }
        $payload = $message['Payload'];
        if (strlen($payload) > 1024) {
            return;
        }
        $state = json_decode($payload, true)['state'] ?? null;
        if ($payload === '' || $state === 'offline' || $state === 'online') {
            $this->storeObservation('LegacyObservations', $message, [], self::LEGACY_OBSERVATION_BYTES, $state !== 'online');
        }
    }
}
