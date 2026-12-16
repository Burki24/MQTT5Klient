<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

/** Lokale Beobachter teilen sich einen begrenzten Sitzungspuffer. Die Filter überleben einen Sitzungswechsel. */
trait TopicObserver
{
    private const OBSERVER_LIMIT = 16;
    private const OBSERVED_LIMIT = 256;
    private const OBSERVER_BUFFER_BYTES = 131072;
    private const OBSERVER_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function RegisterTopicObserver(string $Observer, string $Filter): bool
    {
        if (preg_match('/^[a-zA-Z0-9._:-]{1,64}$/D', $Observer) !== 1 || !Packet::isTopic($Filter, true)) {
            return false;
        }
        // Das gemeinsame Abonnement wird beim Broker verteilt. Lokal zählt nur dessen eigentlicher Filter.
        if (str_starts_with($Filter, '$share/')) {
            $Filter = explode('/', $Filter, 3)[2];
        }
        return $this->locked(function () use ($Observer, $Filter): bool
        {
            $filters = json_decode($this->GetBuffer('TopicObservers'), true) ?? [];
            if (($filters[$Observer] ?? null) === $Filter) {
                return true;
            }
            $replace = isset($filters[$Observer]);
            $filters[$Observer] = $Filter;
            $encoded = json_encode($filters, self::OBSERVER_JSON);
            if (count($filters) > self::OBSERVER_LIMIT || strlen($encoded) > self::OBSERVER_BUFFER_BYTES) {
                return false;
            }
            if ($replace) {
                $this->forgetObserverMessages($Observer);
            }
            return $this->SetBuffer('TopicObservers', $encoded);
        });
    }

    public function UnregisterTopicObserver(string $Observer): bool
    {
        return $this->locked(function () use ($Observer): bool
        {
            $filters = json_decode($this->GetBuffer('TopicObservers'), true) ?? [];
            if (!isset($filters[$Observer])) {
                return false;
            }
            unset($filters[$Observer]);
            $this->forgetObserverMessages($Observer);
            return $this->SetBuffer('TopicObservers', $filters === [] ? '' : json_encode($filters, self::OBSERVER_JSON));
        });
    }

    /** @return list<array{Topic: string, PayloadHex: string, QoS: int, Retain: bool, ExpiresAt: int|float}> */
    public function GetObservedMessages(string $Observer): array
    {
        return $this->locked(function () use ($Observer): array
        {
            if ($this->session()->state['phase'] !== 'online') {
                return [];
            }
            $messages = [];
            foreach ($this->observedEntries() as $entry) {
                if (isset($entry['observers'][$Observer])) {
                    unset($entry['observers']);
                    $messages[] = $entry;
                }
            }
            return $messages;
        });
    }

    /**
     * Liest alle verfügbaren Meldungen zum Filter, auch aus der Zeit vor der Registrierung.
     *
     * @return list<array{Topic: string, PayloadHex: string, QoS: int, Retain: bool, ExpiresAt: int|float}>
     */
    public function GetTopicObserverSnapshot(string $Observer): array
    {
        return $this->locked(function () use ($Observer): array
        {
            $filter = json_decode($this->GetBuffer('TopicObservers'), true)[$Observer] ?? null;
            if ($filter === null || $this->session()->state['phase'] !== 'online') {
                return [];
            }
            $messages = [];
            foreach (['LegacyObservations', 'ObservedMessages'] as $buffer) {
                foreach ($this->observedEntries($buffer) as $entry) {
                    $topic = $entry['Topic'];
                    if (Packet::matchesValidatedFilter($topic, $filter)) {
                        unset($entry['observers']);
                        $messages[$topic] = $entry;
                    }
                }
            }
            return array_values($messages);
        });
    }

    private function observedEntries(string $buffer = 'ObservedMessages'): \Generator
    {
        $now = time();
        foreach (explode("\n", $this->GetBuffer($buffer)) as $line) {
            if ($line !== '') {
                $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if ($entry['ExpiresAt'] === 0 || $entry['ExpiresAt'] > $now) {
                    yield $entry;
                }
            }
        }
    }

    private function forgetObserverMessages(string $observer): void
    {
        $messages = '';
        foreach ($this->observedEntries() as $entry) {
            unset($entry['observers'][$observer]);
            if ($entry['observers'] !== []) {
                $messages .= "\n" . json_encode($entry, self::OBSERVER_JSON);
            }
        }
        $this->SetBuffer('ObservedMessages', $messages);
    }

    /** Wird unter der Sitzungssperre erst nach der MQTT-Freigabe aufgerufen, auch bei QoS 2. */
    private function observePublication(#[\SensitiveParameter] array $message): void
    {
        $filters = $this->GetBuffer('TopicObservers');
        if ($filters === '') {
            return;
        }
        $topic = $message['Topic'];
        $observers = [];
        foreach (json_decode($filters, true) ?? [] as $observer => $filter) {
            if (Packet::matchesValidatedFilter($topic, $filter)) {
                $observers[$observer] = true;
            }
        }
        if ($observers !== []) {
            $this->storeObservation('ObservedMessages', $message, $observers);
        }
    }

    private function storeObservation(string $buffer, #[\SensitiveParameter] array $message, array $observers, int $byteLimit = self::OBSERVER_BUFFER_BYTES, bool $remove = false): void
    {
        $topic = $message['Topic'];
        // Ein JSON-Objekt pro Zeile, immer mit Topic als erstem Feld. JSON maskiert Zeilenumbrüche.
        // So wird beim Empfang nur die betroffene Zeile ersetzt, ohne alle Nutzdaten zu dekodieren.
        $messages = $this->GetBuffer($buffer);
        $start = strpos($messages, "\n" . '{"Topic":' . json_encode($topic, self::OBSERVER_JSON) . ',');
        if ($start !== false) {
            $next = strpos($messages, "\n", $start + 1);
            $messages = substr($messages, 0, $start) . ($next === false ? '' : substr($messages, $next));
        }
        $remaining = $message['Properties']['MessageExpiryInterval'] ?? null;
        if ($remaining !== null && $remaining < 0) {
            $remaining += 4294967296;
        }
        // Auch bei Ablauf oder Übergröße darf der frühere Wert nicht wieder sichtbar werden.
        if (!$remove && $remaining !== 0 && strlen($message['Payload']) <= 65535) {
            $entry = [
                'Topic'      => $topic,
                'PayloadHex' => bin2hex($message['Payload']),
                'QoS'        => $message['QoS'],
                'Retain'     => $message['Retain'],
                'ExpiresAt'  => $remaining === null ? 0 : time() + $remaining,
                'observers'  => $observers
            ];
            $row = "\n" . json_encode($entry, self::OBSERVER_JSON);
            if (strlen($row) <= $byteLimit) {
                $messages .= $row;
            }
        }
        $offset = 0;
        $count = substr_count($messages, "\n");
        while ($count > 1 && ($count > self::OBSERVED_LIMIT || strlen($messages) - $offset > $byteLimit)) {
            $offset = strpos($messages, "\n", $offset + 1);
            --$count;
        }
        $this->SetBuffer($buffer, substr($messages, $offset));
    }
}
