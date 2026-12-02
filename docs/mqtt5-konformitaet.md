# MQTT‑5-Konformitätsprüfung des Klienten

Erstprüfung am 02.12.2026 auf `dev` (`1265785`, Library 0.45). Die Gegenprobe zum Empfangsfenster lief am selben Tag mit dem lokalen Korrekturstand auf Basis von Library 0.46. Geprüft wurde der MQTT‑5-Klient mit seinem Socket unter Symcon 9.0. Mosquitto diente als Gegenstelle.

Die beiden bestätigten Fehler beim Empfangsfenster sind behoben. Die Nachweismatrix nennt die Prüfergebnisse und die verbleibenden Prüfbereiche. Die Prüfbasis ist Abschnitt 7.1.2 mit den zugehörigen Abschnitten der Spezifikation. Anhang B dient als Register der Anforderungsnummern. [OASIS MQTT Version 5.0](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

## Befunde der Erstprüfung zum Empfangsfenster

Der Klient meldet in CONNECT ein Receive Maximum von acht. Die unabhängige TCP-Gegenstelle sendete acht QoS‑2-PUBLISH mit verschiedenen Paketkennungen. Symcon antwortete jeweils mit PUBREC. Die Gegenstelle hielt PUBREL zurück, sodass alle acht Plätze belegt blieben. Zwei getrennte Verbindungen lieferten diese Ergebnisse.

| Neuntes PUBLISH | Beobachtung unter Symcon 9.0 | Bewertung nach Abschnitt 3.3.4 |
| --- | --- | --- |
| QoS 2 | Der Socket sendet `E0 01 93` und schließt die Verbindung. | Erwartete Reaktion bei überschrittenem Receive Maximum. |
| QoS 1 | Symcon liefert die Nachricht aus und der Socket sendet `40 02 00 09` (PUBACK für Kennung 9). | Bestätigte Abweichung. Das Empfangsfenster gilt gemeinsam für QoS 1 und 2. Die erwartete Reaktion ist `DISCONNECT 0x93`. |

Die direkte Session-Prüfung reproduzierte beide Ergebnisse. Die Empfangsprüfung stand zu diesem Zeitpunkt ausschließlich im QoS‑2-Zweig von `incomingPublish()`.

In einer weiteren Gegenprobe hielt der Broker die Sitzung für 60 Sekunden vor. Nach acht PUBREC und einem TCP-Abbruch bestätigte er die fortgesetzte Sitzung mit `Session Present`. Bereits das erste neue QoS‑2-PUBLISH mit Kennung 9 löste `DISCONNECT 0x93` aus. Die acht alten QoS‑2-Vorgänge gehören weiterhin zur Sitzung. Das Empfangsfenster beginnt bei jeder TCP-Verbindung neu. [OASIS MQTT 5, Abschnitte 3.1.2.11.3, 3.3.4 und 4.9](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

## Gegenprobe zum korrigierten Empfangsfenster

Der Transport erfasst die Paketkennungen für QoS 1 und 2 pro TCP/TLS-Verbindung. Er gibt Plätze nach erfolgreichem Schreiben der Abschlussbestätigung frei. Der Splitter hält die offenen QoS‑2-Vorgänge der MQTT-Sitzung vor. [receive_window.go](../Mqtt5Socket/worker/receive_window.go) · [Session.php](../Mqtt5Client/Session.php)

- Auf derselben Verbindung blieb QoS 0 bei acht offenen QoS‑2-Vorgängen zustellbar. Das neunte Paket mit QoS 1 wurde vor der Zustellung mit `DISCONNECT 0x93` abgewiesen.
- Nach `Session Present` nahm der Client trotz acht offenen QoS‑2-Vorgängen der vorherigen Verbindung alle acht neuen QoS‑2-Pakete an. Ein doppeltes PUBLISH mit bereits belegter Paketkennung verbrauchte keinen weiteren Platz.
- Ein PUBREL für ein Paket der alten Verbindung stellte die gepufferten Nutzdaten zu. Ein PUBREL für ein aktuelles Paket führte zu PUBCOMP und gab einen Platz frei. Danach ließ PUBACK erneut einen Platz frei. Bei erneuter Überschreitung mit QoS 2 antwortete der Socket mit `0x93`.
- Die Go- und PHP-Transporttests prüfen zusätzlich die gemeinsame Belegung durch unbestätigtes QoS 1 und 2, die Übertragung einer Bestätigung in einem Paketstapel und den Erhalt der Belegung nach einem nur teilweise geschriebenen PUBACK.
- Die Windows-Gesamtsuite mit Mosquitto 2.1.4 und die TLS-Gegenprobe unter Symcon 9.0 bestanden mit dem korrigierten Transport.

## Nachweismatrix für das TCP/TLS-Profil

Anforderungsnummern in der Tabelle verwenden das Präfix `MQTT-`. Eine Paketfolge in der Windows-VM belegt den jeweiligen Ablauf. Eine Quellprüfung belegt die zugehörige Implementierung. Bedingungen für angebotene Protokollerweiterungen sind im letzten Abschnitt erfasst.

| Bereich und OASIS-Anforderungen | Nachweis am aktuellen Stand | Ergebnis |
| --- | --- | --- |
| UTF‑8, Zeichenkettenpaare, variable Ganzzahlen und Paketaufbau. 1.5.4-1–3, 1.5.5-1, 1.5.7-1, 2.1.3-1, 2.2.1-2, 2.2.2-1 | `Packet::field()`, `readField()`, `variableNumber()`, `readProperties()` und `Session::receive()`. PHP-Tests für fragmentierte Frames, verbotene Bytes und feste Header. In der VM wurde die ungültige Paketlänge mit `0x81` beantwortet. | Quellprüfung und ausgewählte Grenzfälle bestanden. Eine vollständige Unicode-Grenzwertreihe steht aus. |
| CONNECT, feste Felder, Client-ID, Zugangsdaten und Last-Will-Aufbau. 3.1.0-1, 3.1.2-1, 3.1.2-9, 3.1.2-11–13, 3.1.2-16–19, 3.1.3-1–4, 3.1.3-11–12 | `Packet::connect()`. CONNECT war auf der unabhängigen Gegenstelle jeweils das erste Paket mit Protokollversion 5. PHP-Tests prüfen Flags, Broker-Anmeldefehler, Will Delay und geordnetes Trennen. | Bestanden für die geprüften Fälle. Die automatisch erzeugte Client-ID enthält einen Bindestrich außerhalb der vom Server mindestens zu unterstützenden Zeichenmenge nach 3.1.3-5. Das ist eine Interoperabilitätsgrenze bei besonders restriktiven Brokern. |
| Clean Start, Session Present, Sitzungsdauer und Sitzungszustand. 3.1.2-4, 3.1.2-23, 3.2.2-4–5, 4.1.0-1 | `open()`, `establish()`, `suspend()` und `SessionFrames`. Der TCP-Peer gab bei lokalem Ablaufwert null 60 Sekunden vor. Der Klient setzte die Sitzung fort und stellte die gepufferte QoS‑2-Nachricht zu. Fehlendes Ablaufintervall fiel bei der nächsten Verbindung auf den CONNECT-Wert zurück und führte nach dem nächsten Abbruch zu Clean Start. | Bestanden für die geprüften Wiederverbindungen. Der Test betrifft den TCP-Abbruch bei laufendem Symcon. |
| Keepalive. 3.1.2-20–21, 3.2.2-21, 3.12 und 3.13 | `Session::connected()` übernimmt Server Keep Alive. Der TCP-Peer kündigte zwei Sekunden an und beantwortete zwei aufeinanderfolgende PINGREQ mit PINGRESP. PHP-Tests prüfen den Keepalive-Sendeweg bei Broker-Paketlimits von einem und zwei Byte. | Praktische Gegenprobe und Größenprüfung bestanden. Sehr kurze Server-Intervalle unter Last sind offen. |
| Broker-Grenzen für QoS, Retain und ausgehende Paketgröße. 3.2.2-11, 3.2.2-14–15, 3.4.2-2–3, 3.5.2-2–3, 3.6.2-2–3, 3.7.2-2–3, 3.14.2-3–4 | `Session::publish()`, `outgoing()`, `permitsPacketSize()`, `replay()` und der Pfad für DISCONNECT. Stubs prüfen Paketgrenzen auf verschiedenen Sendewegen. In der VM unterblieb das drei Byte große Fehler-DISCONNECT bei einem Broker-Limit von zwei Byte. | Bestanden für die geprüften Fälle. |
| Paket-ID, PUBLISH-Format, Eigenschaften und QoS 0/1/2. 2.2.1-3, 2.2.1-5, 3.3.1-1–4, 3.3.2-1–2, 3.3.2-13–14, 3.3.2-19, 3.3.4-1, 3.3.4-6, 3.4.2-1, 3.5.2-1, 3.6.1-1, 3.6.2-1, 3.7.2-1, 4.3.1-1, 4.3.2-1–5, 4.3.3-1–8, 4.3.3-10–13, 4.5.0-2 | `nextIdentifier()`, `publish()`, `incomingPublish()`, `acknowledge()` und `releaseMessage()`. Mosquitto stellte in der VM Retain-Nachrichten aller drei QoS mit Nutzdaten bis 900 KiB bytegenau zu. PHP-Tests prüfen Grundcodes, Packet-ID und binäre Eigenschaften. Die TCP-Gegenstelle bestätigte den Wechsel von PUBLISH zu PUBREL und die Fortsetzung eingehender und ausgehender Abläufe. | Bestanden für die geprüften Fälle. Das Empfangsfenster wird in einer eigenen Zeile bewertet. |
| Wiederholung und Reihenfolge. 4.4.0-1–2, 4.6.0-1–4 | `replay()` erhält Paketkennungen. Der TCP-Peer beobachtete das erneut gesendete QoS‑1-PUBLISH mit DUP und QoS‑2-PUBREL in PUBREC-Empfangsreihenfolge trotz doppeltem PUBREC. PHP-Tests prüfen abgelehnte Veröffentlichungen, reduziertes Empfangsfenster beim Senden und Wiederholung ohne neue Kennungen. | Bestanden für die geprüften Fälle. |
| SUBSCRIBE, UNSUBSCRIBE, Bestätigungen und Topics. 3.8.1-1, 3.8.3-1–2, 3.8.3-4, 3.10.1-1, 3.10.3-1–2, 4.7.0-1, 4.7.1-1–2, 4.7.3-1–3, 4.8.2-1–2 | `Packet::isTopic()`, `subscribe()`, `unsubscribe()`, `subscriptionRestriction()` und `subscriptionResult()`. Der Peer sah nur den erlaubten exakten Filter. PHP-Tests prüfen Skriptabos sowie gültige und ungültige SUBACK/UNSUBACK. Die Quellprüfung bestätigt, dass Shared-Abos mit No Local abgelehnt werden. | Bestanden für die geprüften Fälle. |
| Sende- und Empfangsfenster. 3.3.4-7–9 und 4.9.0-1–3 | `Session::publish()` und `replay()` begrenzen ausgehende Veröffentlichungen. Die Gegenprobe unter Symcon 9.0 deckt die gemeinsame Empfangsgrenze und das neue Fenster nach der Sitzungsfortsetzung ab. | Beide Abweichungen aus der Erstprüfung sind behoben und erneut geprüft. |
| Trennen, Fehlerursachen und geordneter Transport. 3.14.1-1, 3.14.2-1, 3.14.4-1–2, 4.2.0-1, 4.13.2-1 | Socket und Transportprozess verwenden einen geordneten TCP/TLS-Bytestrom. Der Peer beobachtete `DISCONNECT 0x82` für einen ungültigen SUBACK und `0x81` für eine ungültige Länge, jeweils mit anschließendem Verbindungsende. Wiederverbindung und erneutes Abonnieren liefen durch. | Bestanden für die geprüften Fälle. |

## Erweiterungen und verbleibende Prüfbereiche

- **Topic Aliases.** CONNECT meldet kein positives Topic Alias Maximum. Der Klient sendet keine Zuordnungen und weist ankommende Aliases zurück. Damit greifen die Grenzen aus 3.2.2-17–18 und 3.3.2-7–10 für den aktuell angebotenen Funktionsumfang. Die Nutzung von Alias-Zuordnungen gehört zu Schritt 6.
- **Subscription Identifier und zusätzliche Eigenschaften.** Der Klient sendet keine Subscription Identifier. Eingehende Identifier werden auf den Wertebereich geprüft. Eine Zuordnung zu tatsächlich benutzten Identifiers wird mit deren Einführung benötigt. Retain As Published, weitere Retain-Handling-Optionen und zusätzliche Will-Eigenschaften gehören zu Schritt 5.
- **AUTH und WebSocket.** CONNECT kündigt keine Authentication Method an und der Klient sendet keine AUTH-Pakete. Die Regeln für einen erweiterten Authentifizierungsaustausch in 3.1.2-30, 3.15.2 und 4.12 gelten bei dessen Nutzung. Kapitel 6 betrifft MQTT über WebSocket. Beide Erweiterungen liegen in Schritt 7.
- **Plattformen und Gegenstellen.** Die native Prüfung lief auf Windows x64. Der unabhängige TCP-Peer erzeugt MQTT-Pakete selbst und kann seltene Broker-Antworten gezielt reproduzieren. Die Prüfung mit einer zweiten vollständigen Broker-Implementierung sowie native ARM- und SymBox-Läufe stehen offen.

## Ausgeführte Prüfungen

- **Natives Symcon 9.0 mit Mosquitto.** Die VM-Dateien für Klient, Socket und Broker wurden mit dem Arbeitsstand per SHA‑256 verglichen. Mosquitto lieferte Retain-Nachrichten mit 320 bis 900 KiB über beide Symcon-Datenflüsse. Ausgehendes QoS 2, Wiederverbindung und erneutes Abonnieren nach dem Broker-Neustart liefen bis zur anschließenden Logprüfung durch. Diese eigenständige Debug-Prüfung fand für den Splitter nur eine kurze Datei ohne die erwarteten Einträge. Die danach geplante Thread-Beobachtung lief in diesem Durchgang nicht.
- **Natives Symcon 9.0 mit Mosquitto über TLS.** Ein unbekanntes Zertifikat wurde abgewiesen. Mit der konfigurierten CA und einem verschlüsselten PEM-Clientschlüssel funktionierten Datenempfang, Wiederverbindung und erneutes Abonnieren nach einem Broker-Neustart.
- **Natives Symcon 9.0 mit unabhängiger TCP-Gegenstelle.** Sitzungsfortsetzung, PUBREL-Reihenfolge, Filterauswahl, Fehler-DISCONNECT, Paketlimit, Keepalive und Wiederverbindung sind reproduziert. Die beiden Empfangsfenster-Fehler sind oben belegt.
- **Automatisierte Prüfungen unter Windows.** `php tests/run.php` bestand in einem eigenen temporären Datenverzeichnis mit SymconStubs und Mosquitto 2.1.4. `phpunit tests/ValidateStructureTest.php` bestand mit zwei Tests und 148 Assertions. `go test -count=1 ./...` im Transportordner und die PHP-Syntaxprüfung bestanden.
