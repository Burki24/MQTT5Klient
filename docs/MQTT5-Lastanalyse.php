<?php

declare(strict_types=1);

// Als eigenes PHP-Skript in Symcon anlegen und einmal manuell ausführen.
$messdauer = 300; // Sekunden
$topicsImKlartext = false; // Nur bei Bedarf lokal aktivieren.

if (!function_exists('IPS_GetScriptThreadList') || !isset($_IPS['SELF']) || $_IPS['SELF'] <= 0) {
    exit("Bitte als eigenes PHP-Skript in der Symcon-Konsole speichern und einmal manuell ausführen.\n");
}

$skript = (int) $_IPS['SELF'];
$timerAufruf = ($_IPS['SENDER'] ?? '') === 'TimerEvent';
$sperre = 'MQTT5Lastanalyse.' . $skript;
if (!IPS_SemaphoreEnter($sperre, 1)) {
    return;
}

$variableFinden = static function (string $ident) use ($skript): int
{
    return (int) @IPS_GetObjectIDByIdent($ident, $skript);
};

$variableAnlegen = static function (string $ident, string $name, bool $versteckt) use ($skript, $variableFinden): int
{
    $id = $variableFinden($ident);
    if ($id === 0) {
        $id = IPS_CreateVariable(3);
        IPS_SetParent($id, $skript);
        IPS_SetIdent($id, $ident);
        IPS_SetName($id, $name);
        IPS_SetHidden($id, $versteckt);
    }
    if (!IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType'] !== 3) {
        throw new RuntimeException('Die Analysevariable ' . $ident . ' ist keine Textvariable.');
    }
    return $id;
};

$entdeckeInstanzen = static function (): array
{
    $module = [
        '{716F9DC4-D5C0-4EA9-9160-48284EF1B719}' => 'Client',
        '{984F62B0-BD0F-4FE5-B50A-B9B25CDED945}' => 'Socket',
        '{7B0A22DD-3D1D-4812-A178-64F11B37A17D}' => 'Client',
        '{58114D36-F301-4B65-B1B9-E13219051059}' => 'Socket',
        '{B69010EA-96D5-46DF-B885-24821B8C8DBD}' => 'Util'
    ];
    $vorhanden = array_fill_keys(array_map('strtoupper', IPS_GetModuleList()), true);
    $instanzen = $nachrichten = $abbrueche = [];
    $util = 0;
    foreach (array_intersect_key($module, $vorhanden) as $guid => $typ) {
        foreach (IPS_GetInstanceListByModuleID($guid) as $id) {
            if ($typ === 'Util') {
                $util = $id;
                continue;
            }
            $instanzen[$id] = $typ;
            if ($typ !== 'Client') {
                continue;
            }
            foreach (IPS_GetChildrenIDs($id) as $kind) {
                $objekt = IPS_GetObject($kind);
                if ($objekt['ObjectType'] !== 2) {
                    continue;
                }
                if ($objekt['ObjectIdent'] === 'LastMessage') {
                    $nachrichten[$id] = $kind;
                } elseif ($objekt['ObjectIdent'] === 'LastInterruptionAt') {
                    $abbrueche[$id] = $kind;
                }
            }
        }
    }
    return [$instanzen, $nachrichten, $abbrueche, $util];
};

$liesStatus = static function (array $zustand): array
{
    $werte = [];
    foreach ($zustand['mqtt'] as $id => $typ) {
        if (!IPS_InstanceExists($id)) {
            continue;
        }
        $instanz = IPS_GetInstance($id);
        $abbruch = $zustand['abbruchVariablen'][$id] ?? 0;
        $werte[$id] = [
            $instanz['InstanceStatus'],
            $instanz['InstanceChanged'],
            $instanz['ConnectionID'],
            $abbruch > 0 && IPS_VariableExists($abbruch) ? GetValueInteger($abbruch) : null
        ];
    }
    return $werte;
};

$liesTimer = static function (array $mqtt): array
{
    $werte = [];
    foreach (IPS_GetTimerList() as $id) {
        $timer = IPS_GetTimer($id);
        $instanz = $timer['InstanceID'] ?? 0;
        if (($mqtt[$instanz] ?? '') === 'Socket' && ($timer['Name'] ?? '') === 'TransportTick') {
            $werte[$instanz] = $timer['Interval'];
        }
    }
    return $werte;
};

$bezeichneTopic = static function (string $topic, array $zustand): string
{
    if ($zustand['klartext']) {
        $einzeilig = preg_replace('~[\x00-\x1f\x7f]~u', '?', $topic) ?? '?';
        return mb_strimwidth($einzeilig, 0, 120, '…', 'UTF-8');
    }
    $teile = explode('/', $topic);
    $wurzel = mb_strtolower($teile[0], 'UTF-8');
    $kennung = substr(hash_hmac('sha256', $topic, $zustand['salz']), 0, 12);
    if (!in_array($wurzel, ['dingz', 'zigbee2mqtt', 'homeassistant', 'shellies', 'shelly', 'tele', 'stat', 'cmnd', '$sys'], true)) {
        return 'MQTT / Topic ' . $kennung;
    }
    $sichtbar = $wurzel;
    if ($wurzel === 'dingz') {
        $bereich = $teile[3] ?? '';
        $art = $teile[4] ?? '';
        if (count($teile) === 3 && in_array($teile[2], ['online', 'last_alive', 'announce'], true)) {
            $sichtbar .= '/+/' . $teile[2];
        } elseif (in_array($bereich, ['event', 'sensor', 'state', 'power', 'energy'], true)
            && in_array($art, ['pir', 'button', 'light', 'temperature', 'motor', 'input', 'thermostat'], true)) {
            $sichtbar .= '/+/+/' . $bereich . '/' . $art;
        }
    }
    return $sichtbar . ' / Topic ' . $kennung;
};

$liesLog = static function (array &$zustand): void
{
    $util = $zustand['util'];
    if ($util === 0 || !function_exists('UC_GetLastLogMessages')) {
        return;
    }
    $zustand['logVerfuegbar'] = true;
    $gelesen = [];
    foreach ([3, 4] as $typ) {
        foreach (UC_GetLastLogMessages($util, $typ) as $eintrag) {
            if ($eintrag['TimeStamp'] < (int) $zustand['startZeit']) {
                continue;
            }
            $key = hash('sha256', json_encode([$typ, $eintrag['TimeStamp'], $eintrag['SenderID'], $eintrag['Message']], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            $gelesen[$key] = ($gelesen[$key] ?? 0) + 1;
            if ($gelesen[$key] <= ($zustand['logGelesen'][$key] ?? 0)) {
                continue;
            }
            $zustand['meldungen'][$typ]++;
            if (preg_match('~Ausführung verworfen|execution discarded|too many concurrent PHP|zu\s*viel(?:e)? gleichzeitige PHP~iu', $eintrag['Message']) === 1) {
                $zustand['verworfen']++;
            }
        }
    }
    $zustand['logGelesen'] = $gelesen;
};

$stichprobe = static function (array &$z) use ($skript, $bezeichneTopic): void
{
    $aktiv = $ausfuehrungen = $mqttAktiv = 0;
    $belegung = $aktionen = $skripte = [];
    foreach (IPS_GetScriptThreadList() as $threadID) {
        $thread = IPS_GetScriptThread($threadID);
        $ausfuehrungen += $thread['ExecuteCount'];
        if ($thread['StartTime'] === 0) {
            continue;
        }
        if ($thread['ScriptID'] === $skript) {
            $eigenerPlatz = true;
            continue;
        }
        $aktiv++;
        $sender = $thread['SenderID'] ?: $thread['ScriptID'];
        $belegung[$sender] = ($belegung[$sender] ?? 0) + 1;
        $art = $thread['Sender'];
        if ($art === 'PHPModule') {
            $art = basename(str_replace('\\', '/', $thread['FilePath']));
        }
        $handler = match (true) {
            $art === 'Timer: TransportTick'                                                                              => $art,
            str_contains($art, 'Timer')                                                                                  => 'Timer',
            in_array($art, ['RequestAction', 'ReceiveData', 'ForwardData', 'MessageSink', 'Execute', 'RunScript'], true) => $art,
            default                                                                                                      => 'sonstiger Aufruf'
        };
        $aktionen[$sender][$handler] = ($aktionen[$sender][$handler] ?? 0) + 1;
        if ($thread['ScriptID'] > 0 && $thread['ScriptID'] !== $sender) {
            $skripte[$sender][$thread['ScriptID']] = true;
        }
        $mqttAktiv += (int) isset($z['mqtt'][$sender]);
    }

    $queue = $z['util'] > 0 && function_exists('UC_GetKernelStatistics') ? (UC_GetKernelStatistics($z['util'])['RequestQueueSize'] ?? null) : null;
    $voll = $aktiv + (int) ($eigenerPlatz ?? false) >= $z['plaetze'];
    $stau = (is_int($queue) && $queue > 0) || $voll;
    $z['queueVerfuegbar'] = $z['queueVerfuegbar'] || is_int($queue);
    $z['queuePeak'] = max($z['queuePeak'], $queue ?? 0);
    $z['queueTreffer'] += (int) (($queue ?? 0) > 0);
    $z['stauTreffer'] += (int) $stau;
    $z['vollTreffer'] += (int) $voll;
    if ($aktiv > $z['peak']) {
        $z['peak'] = $aktiv;
        $z['peakZeit'] = time();
    }
    $z['mqttPeak'] = max($z['mqttPeak'], $mqttAktiv);
    $z['summeAktiv'] += $aktiv;
    $z['messpunkte']++;
    // Eine Timer-Ausführung pro Aufruf abziehen, auch bei drei Stichproben im selben Aufruf.
    $zaehler = $ausfuehrungen - $z['timerAufrufe'];
    $z['ersterZaehler'] ??= $zaehler;
    $z['letzterZaehler'] = $zaehler;

    foreach ($belegung as $id => $anzahl) {
        $quelle = $z['quellen'][$id] ?? ['gesamt' => 0, 'stau' => 0, 'peak' => 0, 'aktionen' => [], 'skripte' => []];
        $quelle['gesamt'] += $anzahl;
        $quelle['stau'] += $stau ? $anzahl : 0;
        $quelle['peak'] = max($quelle['peak'], $anzahl);
        foreach ($aktionen[$id] as $art => $treffer) {
            $quelle['aktionen'][$art] = ($quelle['aktionen'][$art] ?? 0) + $treffer;
        }
        $quelle['skripte'] += $skripte[$id] ?? [];
        $z['quellen'][$id] = $quelle;
    }

    foreach ($z['nachrichtVariablen'] as $id => $variable) {
        if (!IPS_VariableExists($variable)) {
            continue;
        }
        $wert = GetValueString($variable);
        $hash = hash('sha256', $wert);
        if ($hash === ($z['letzteWerte'][$id] ?? '')) {
            continue;
        }
        $z['letzteWerte'][$id] = $hash;
        $nachricht = json_decode($wert, true);
        $topic = $nachricht['Topic'] ?? null;
        $zeit = $nachricht['ReceivedAt'] ?? null;
        if (!is_string($topic) || ((is_int($zeit) || is_float($zeit)) && $zeit < $z['startZeit'])) {
            continue;
        }
        $key = '#' . $id . ' ' . $bezeichneTopic($topic, $z);
        $z['topics'][$key] = ($z['topics'][$key] ?? 0) + 1;
    }
};

$formatiereBericht = static function (array $z, float $ende) use ($liesStatus, $liesTimer): string
{
    $dauer = $ende - $z['startZeit'];
    $messpunkte = max(1, $z['messpunkte']);
    $text = [
        sprintf('MQTT5-Lastanalyse | Symcon %s | %s bis %s', IPS_GetKernelVersion(), date('d.m.Y H:i:s', (int) $z['startZeit']), date('H:i:s', (int) $ende)),
        sprintf('%.1f Sekunden | %d Stichproben | %d PHP-Skriptplätze', $dauer, $z['messpunkte'], $z['plaetze']),
        sprintf('Systemweit gleichzeitig ohne Analyse: Ø %.2f / Spitze %d%s | davon direkt MQTT zugeordnet: Spitze %d', $z['summeAktiv'] / $messpunkte, $z['peak'], $z['peakZeit'] > 0 ? ' um ' . date('H:i:s', $z['peakZeit']) : '', $z['mqttPeak']),
        sprintf('Systemweit ca. %.1f Skriptausführungen/s ohne Analyse | alle Plätze inkl. Analyse belegt: %d Stichproben', max(0, $z['letzterZaehler'] - ($z['ersterZaehler'] ?? 0)) / max(1.0, $dauer), $z['vollTreffer']),
        $z['queueVerfuegbar'] ? sprintf('Skriptwarteschlange: Spitze %d | belegt in %d Stichproben', $z['queuePeak'], $z['queueTreffer']) : 'Skriptwarteschlange: Statistik nicht verfügbar.',
        $z['logVerfuegbar'] ? sprintf('Im regelmäßig gelesenen Logpuffer: %d Meldungen zu verworfenen Skripten, %d Warnungen, %d Fehler', $z['verworfen'], $z['meldungen'][3], $z['meldungen'][4]) : 'Logpuffer: Statistik nicht verfügbar.',
        '',
        'Priorisierte Skriptquellen (alle erfassten Sender)',
        $z['stauTreffer'] > 0
            ? 'Priorität nach belegten Plätzen bei Warteschlange oder voller Belegung, danach nach Gesamtbelegung.'
            : 'Priorität nach Gesamtbelegung. In den Stichproben wurde kein Stau erkannt.',
        'Gesamt und bei Stau sind aufsummierte belegte Plätze über die Stichproben. Spitze ist gleichzeitig.'
    ];
    $quellen = $z['quellen'];
    uasort($quellen, static fn (array $a, array $b): int => [$b['stau'], $b['gesamt'], $b['peak']] <=> [$a['stau'], $a['gesamt'], $a['peak']]);
    if ($quellen === []) {
        $text[] = 'Keine aktiven Skriptquellen beobachtet.';
    }
    $rang = 0;
    foreach ($quellen as $id => $quelle) {
        arsort($quelle['aktionen']);
        $aktionen = [];
        foreach ($quelle['aktionen'] as $art => $anzahl) {
            $aktionen[] = $art . ' ' . $anzahl;
        }
        $scripts = $quelle['skripte'] !== [] ? ' | Skripte #' . implode(', #', array_keys($quelle['skripte'])) : '';
        $rolle = isset($z['mqtt'][$id]) ? ' MQTT ' . $z['mqtt'][$id] : '';
        $text[] = sprintf('%d. %s%s | bei Stau %d | gesamt %d | Spitze %d | %s%s', ++$rang, $id > 0 ? '#' . $id : 'Sender ohne ID', $rolle, $quelle['stau'], $quelle['gesamt'], $quelle['peak'], implode(', ', $aktionen), $scripts);
    }
    $text[] = '';
    $text[] = 'MQTT5-Instanzen';
    $status = $liesStatus($z);
    $timer = $liesTimer($z['mqtt']);
    foreach ($z['mqtt'] as $id => $typ) {
        if (!isset($status[$id])) {
            $text[] = '#' . $id . ' ' . $typ . ' | Instanz entfernt';
            continue;
        }
        [$code, , $gateway] = $status[$id];
        $verbindung = $typ === 'Client' ? ' | Gateway #' . $gateway : ' | Timer ' . ($z['timerVorher'][$id] ?? '?') . ' → ' . ($timer[$id] ?? '?') . ' ms';
        $wechsel = ($z['statusVorher'][$id] ?? null) !== $status[$id] ? ' | Status oder Verbindung im Messfenster geändert' : '';
        $text[] = sprintf('#%d %s | Status %d%s%s', $id, $typ, $code, $verbindung, $wechsel);
    }
    if ($z['mqtt'] === []) {
        $text[] = 'Keine MQTT5Klient-Instanzen gefunden. Die systemweite Messung gilt trotzdem.';
    }
    $text[] = '';
    $text[] = 'Alle beobachteten MQTT-Topics aus „Letzte Nachricht“ (Stichprobenzahlen)';
    $topics = $z['topics'];
    arsort($topics);
    foreach ($topics as $topic => $anzahl) {
        $text[] = sprintf('%5d  %s', $anzahl, $topic);
    }
    if ($topics === []) {
        $text[] = 'Keine neuen MQTT-Nachrichten in den Stichproben gesehen.';
    }
    return implode("\n", $text);
};

$statusID = 0;
$berichtID = 0;
try {
    $statusID = $variableFinden('MQTT5AnalyseStatus');
    $berichtID = $variableFinden('MQTT5AnalyseBericht');
    $z = $statusID > 0 ? json_decode(GetValueString($statusID), true, 512, JSON_THROW_ON_ERROR) : null;
    if (!$timerAufruf) {
        if (is_array($z) && $z['kernelStart'] === IPS_GetKernelStartTime() && IPS_GetScriptTimer($skript) > 0) {
            printf("Die Analyse läuft bereits. Den Bericht findest du unter diesem Skript (#%d).\n", $berichtID);
            return;
        }
        if (IPS_GetScriptTimer($skript) > 0 && $statusID === 0) {
            throw new RuntimeException('Dieses Skript hat bereits einen Timer. Bitte ein neues Skript für die Analyse anlegen.');
        }
        $statusID = $variableAnlegen('MQTT5AnalyseStatus', 'MQTT5-Analyse (Messdaten)', true);
        $berichtID = $variableAnlegen('MQTT5AnalyseBericht', 'MQTT5-Analysebericht', false);
        [$mqtt, $nachrichten, $abbrueche, $util] = $entdeckeInstanzen();
        $startZeit = microtime(true);
        $z = [
            'startZeit'           => $startZeit,
            'frist'               => hrtime(true) / 1e9 + max(5, $messdauer),
            'kernelStart'         => IPS_GetKernelStartTime(),
            'klartext'            => $topicsImKlartext,
            'salz'                => bin2hex(random_bytes(16)),
            'mqtt'                => $mqtt,
            'nachrichtVariablen'  => $nachrichten,
            'abbruchVariablen'    => $abbrueche,
            'util'                => $util,
            'plaetze'             => count(IPS_GetScriptThreadList()),
            'letzteWerte'         => array_map(static fn (int $id): string => hash('sha256', GetValueString($id)), $nachrichten),
            'timerAufrufe'        => 0,
            'messpunkte'          => 0,
            'peak'                => 0,
            'peakZeit'            => 0,
            'mqttPeak'            => 0,
            'queuePeak'           => 0,
            'queueTreffer'        => 0,
            'queueVerfuegbar'     => false,
            'stauTreffer'         => 0,
            'vollTreffer'         => 0,
            'summeAktiv'          => 0,
            'ersterZaehler'       => null,
            'letzterZaehler'      => 0,
            'letztesLog'          => 0,
            'logVerfuegbar'       => false,
            'logGelesen'          => [],
            'meldungen'           => [3 => 0, 4 => 0],
            'verworfen'           => 0,
            'quellen'             => [],
            'topics'              => []
        ];
        $z['statusVorher'] = $liesStatus($z);
        $z['timerVorher'] = $liesTimer($mqtt);
        SetValueString($statusID, json_encode($z, JSON_THROW_ON_ERROR));
        SetValueString($berichtID, 'Analyse läuft. Beginn ' . date('H:i:s', (int) $startZeit) . ', geplantes Ende ' . date('H:i:s', (int) $startZeit + max(5, $messdauer)) . '.');
        if (!IPS_SetScriptTimer($skript, 1)) {
            throw new RuntimeException('Der Timer der Analyse konnte nicht gestartet werden.');
        }
        printf("Analyse läuft im Hintergrund. Nach %d Sekunden steht das Ergebnis unter diesem Skript in „MQTT5-Analysebericht“ (#%d).\n", max(5, $messdauer), $berichtID);
        return;
    }

    if (!is_array($z)) {
        if ($statusID > 0) {
            IPS_SetScriptTimer($skript, 0);
        }
        return;
    }
    if ($z['kernelStart'] !== IPS_GetKernelStartTime() || $berichtID === 0) {
        throw new RuntimeException('Symcon wurde während der Analyse neu gestartet oder die Berichtsvariable wurde entfernt.');
    }

    $z['timerAufrufe']++;
    for ($i = 0; $i < 3 && hrtime(true) / 1e9 < $z['frist']; $i++) {
        $stichprobe($z);
        // Wechselnde Abstände vermeiden eine feste Phasenlage zum Transporttimer.
        if ($i < 2) {
            $rest = ($z['frist'] - hrtime(true) / 1e9) * 1_000_000;
            if ($rest > 0) {
                usleep(min((int) $rest, 108_000 + ($z['messpunkte'] % 9) * 15_000));
            }
        }
    }
    $ende = microtime(true);
    $fertig = hrtime(true) / 1e9 >= $z['frist'];
    if ($fertig || $ende - $z['letztesLog'] >= 3) {
        $liesLog($z);
        $z['letztesLog'] = $ende;
    }
    if ($fertig) {
        IPS_SetScriptTimer($skript, 0);
        SetValueString($statusID, 'null');
        SetValueString($berichtID, $formatiereBericht($z, $ende));
        return;
    }
    SetValueString($statusID, json_encode($z, JSON_THROW_ON_ERROR));
} catch (Throwable $fehler) {
    if ($statusID > 0 && IPS_VariableExists($statusID)) {
        IPS_SetScriptTimer($skript, 0);
        SetValueString($statusID, 'null');
    }
    if ($berichtID > 0 && IPS_VariableExists($berichtID)) {
        SetValueString($berichtID, 'Analyse abgebrochen. ' . $fehler->getMessage());
    }
    echo 'Analyse abgebrochen. ' . $fehler->getMessage() . PHP_EOL;
} finally {
    IPS_SemaphoreLeave($sperre);
}
