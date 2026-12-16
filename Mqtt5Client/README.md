# MQTT 5 Client

[![Symcon](https://img.shields.io/badge/Symcon-PHPModul-brown.svg)](https://www.symcon.de)
[![Modulversion](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FMQTT5Klient%2Frefs%2Fheads%2Fdev%2Flibrary.json&query=%24.version&label=Modulversion&color=blue)](https://github.com/Burki24/MQTT5Klient/blob/dev/library.json)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.0%2B-blue.svg)](../library.json)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-brightgreen.svg)](../LICENSE)
[![Check Style](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml?query=branch%3Adev)
[![Tests](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml?query=branch%3Adev)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#spenden)

Der MQTT‑5-Klient sendet und empfängt Nachrichten in Symcon ab 9.0. Die Instanz ist ein Splitter und verwendet einen verbundenen [MQTT 5 Socket](../Mqtt5Socket/README.md) als I/O.

## Einrichtung

1. Lege eine Instanz **MQTT 5 Client** an und verbinde sie mit einer Instanz **MQTT 5 Socket**. Die Verwaltungskonsole bietet den Socket als übergeordnete Instanz an. Trage im Socket Host, Port und gegebenenfalls TLS- oder [WebSocket-Einstellungen](../Mqtt5Socket/README.md#websocket-und-wss) ein. Für einen lokalen Mosquitto-Broker über TCP sind `127.0.0.1` und `1883` üblich. Aktiviere den Socket und übernimm seine Einstellungen.
2. Trage im **MQTT 5 Client** bei Bedarf MQTT-Benutzername und Passwort ein. Wenn die Client-ID leer bleibt, erzeugt die Instanz eine eigene.
3. Füge unter **Abonnements** je Topic-Filter eine Zeile hinzu und wähle QoS 0, 1 oder 2. Der Filter `beispiel` empfängt nur Nachrichten auf genau diesem Topic. Mit `beispiel/#` empfängst du auch dessen Untertopics. Ein führender Schrägstrich gehört zum Topic und muss mit den gesendeten Topics übereinstimmen. **Eigene Nachrichten ausblenden** aktiviert die MQTT‑5-Option *No Local* für dieses Abonnement.
4. Aktiviere den Klienten und übernimm die Änderungen. Die Variable **Verbindung** zeigt den aktuellen Sitzungsstatus. Nach einer Unterbrechung startet der Socket die Verbindung erneut. Die Variablen **Letzte Unterbrechung** und **Grund der letzten Unterbrechung** zeigen Zeitpunkt und Ursache des letzten Ausfalls einer laufenden Sitzung auch nach der Wiederverbindung.

Meldet der Broker, dass er Platzhalter (`+` und `#`), gemeinsame Abonnements (`$share/…`) oder Abo-Kennungen nicht unterstützt, überspringt der Klient die betroffenen Filter. Die übrigen Abonnements werden eingerichtet. In **Abo-Bestätigungen** steht für übersprungene Filter der Grundcode `0xA2`, `0x9E` oder `0xA1`. Bei einem entsprechenden Aufruf aus einem Skript wird der Filter mit einer Fehlermeldung abgelehnt.

Über den verbundenen Socket kann der Klient [Broker-Umleitungen](../Mqtt5Socket/README.md#broker-umleitungen) folgen. An einer anderen Adresse startet er eine neue Sitzung und stellt die Abonnements wieder her. Offene QoS-Sendungen der bisherigen Sitzung erhalten den Status `aborted`. Während des Wechsels zeigt **Verbindung** den Umleitungsgrund. Bei einer Umleitung aus einer laufenden Sitzung bleibt er unter **Grund der letzten Unterbrechung** abrufbar.

### Erweiterte MQTT‑5-Anmeldung

Wähle unter **MQTT-Anmeldung** den Eintrag **SCRAM-SHA-256**, wenn der Zielbroker dafür eingerichtet ist. Trage Benutzername und Passwort ein. Für SCRAM akzeptiert der Klient druckbare ASCII-Zeichen in beiden Feldern. Das Passwort wird hierbei für die Berechnung des Client-Nachweises verwendet. Der Klient prüft anschließend auch den Nachweis des Brokers. Die bisherige Anmeldung mit Benutzername und Passwort bleibt die Voreinstellung. [MQTT‑5-Spezifikation, Abschnitt 4.12](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html) · [RFC 7677](https://www.rfc-editor.org/rfc/rfc7677.html)

Nach erfolgreicher Anmeldung startet **Erneut authentifizieren** einen neuen Austausch auf derselben Verbindung. In einem Skript übernimmt das `MOSQ5_Reauthenticate($InstanzID)`. Der Rückgabewert `true` bestätigt den Start. Das Ergebnis steht in der Variable **Verbindung**. Während des Austauschs können weiterhin Nachrichten übertragen werden. Schlägt die Authentifizierung fehl, schließt der Klient die Verbindung.

### Optionen je Abonnement

- **Abo-Kennung** erlaubt Werte von `1` bis `268435455`. `0` sendet das Abonnement ohne Kennung. Empfangene Kennungen erscheinen in `Properties.SubscriptionIdentifiers` der Nachrichten in Symcon. Bei überlappenden Filtern kann der Broker mehrere Kennungen mitliefern.
- **Retain-Flag übernehmen** übernimmt für weitergeleitete Nachrichten das Retain-Flag der ursprünglichen Veröffentlichung.
- **Retain-Nachrichten beim Abonnieren** legt fest, wann der Broker bereits gespeicherte Nachrichten zustellt. **Automatisch** entspricht bei einer neuen Sitzung dem Wert `0` und bei erneutem Abonnieren in einer fortgesetzten Sitzung dem Wert `1`. Bestehende Einträge verwenden diese Einstellung.

| Wert für Skripte | Retain Handling |
| --- | --- |
| `-1` | Automatisch |
| `0` | Bei jedem Abonnieren |
| `1` | Nur bei neuen Abos |
| `2` | Keine bereits gespeicherten Retain-Nachrichten |

Beim Einrichten eines gemeinsamen Abonnements liefert der Broker keine bereits gespeicherten Retain-Nachrichten. [MQTT‑5-Spezifikation](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

### Sitzungen nach Verbindungsabbrüchen fortsetzen

Unter **Gewünschte Sitzungsdauer nach Trennung in Sekunden** steht standardmäßig `0`. Damit fordert der Klient an, die Sitzung beim Trennen zu beenden. Beim Wiederverbinden abonniert er dann neu. Trage beispielsweise `60` Sekunden ein, um eine Sitzung über eine kurze Unterbrechung hinweg fortsetzen zu können. Kündigt der Broker beim Verbindungsaufbau eine eigene Sitzungsdauer an, gilt sein Wert auch bei lokal eingestellter `0`. Verwende für jede gleichzeitig genutzte Klienteninstanz eine eigene Client-ID.

Bestätigt der Broker die fortgesetzte Sitzung, bleiben die bestehenden Abonnements aktiv und der Klient führt offene QoS‑1- und QoS‑2-Sendungen mit ihrer bisherigen Referenz fort. Offene QoS‑2-Freigaben wiederholt er mit denselben Paketkennungen in der Reihenfolge der zugehörigen Broker-Bestätigungen (`PUBREC`). Der Broker kann während der Unterbrechung wartende Nachrichten zustellen. Der Klient nimmt neue Sendeaufträge entgegen, sobald er die noch zu wiederholenden Pakete übertragen hat. Ist die Sitzung abgelaufen oder hat der Broker sie verloren, abonniert der Klient neu und setzt offene Sendungen der alten Sitzung auf `aborted`.

Der Klient hält den Sitzungszustand im Arbeitsspeicher von Symcon und offene MQTT-Pakete vorübergehend im lokalen Symcon-Cache. Nach einem Neustart von Symcon, einem Gateway-Wechsel oder dem Anwenden der Instanzkonfiguration beginnt eine neue Sitzung. Die Broker-Einstellungen können die Sitzungslaufzeit und die Menge wartender Nachrichten begrenzen.

Der Klient kündigt für jede TCP/TLS-Verbindung ein gemeinsames Empfangsfenster für acht offene QoS‑1- und QoS‑2-Veröffentlichungen an. Gesendete Abschlussbestätigungen geben Plätze frei. Bei einer Sitzungsfortsetzung startet das Fenster der neuen Verbindung leer. Offene QoS‑2-Vorgänge der bisherigen Sitzung können weiterhin abgeschlossen werden.

### Topic Aliases

Unter **Topic-Aliases für den Empfang** stellst du das in CONNECT angekündigte Limit ein. Die Voreinstellung erlaubt acht Zuordnungen. Mit `0` schaltest du den Empfang von Aliases aus. Symcon erhält bei jeder Nachricht den aufgelösten Topic-Namen.

Beim Senden verwendet der Klient automatisch bis zu acht Aliases innerhalb des vom Broker mitgeteilten Limits. Die erste Nachricht einer Zuordnung enthält den Topic-Namen und die Alias-Nummer. Folgende Nachrichten können allein die Nummer verwenden. Bei einem Broker-Limit von `0`, ohne mitgeteiltes Limit oder bei belegten Zuordnungen sendet der Klient für weitere Topics den vollständigen Namen.

Die Zuordnungen beginnen je Verbindung leer. Offene QoS‑1- und QoS‑2-Veröffentlichungen wiederholt der Klient gegebenenfalls mit vollständigem Topic-Namen. Dabei gelten die Paketgrenzen der neuen Verbindung. Bei eingehendem QoS 2 bleibt das beim Empfang aufgelöste Topic bis zur Zustellung gespeichert. [MQTT‑5-Spezifikation](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

### Offline-Nachricht bei einem Verbindungsabbruch

Aktiviere unter **Last Will** die Offline-Nachricht. Lege ihr Topic, den Inhalt, QoS und Retain fest. **Will Delay in Sekunden** gibt dem Klienten Zeit, dieselbe Sitzung wieder aufzunehmen. Endet die Sitzung früher, kann Mosquitto die Nachricht schon beim Sitzungsende veröffentlichen. Mit einer wirksamen Sitzungsdauer von `0` kann die Nachricht deshalb sofort erscheinen.

Optional kannst du das Datenformat, einen Inhaltstyp wie `application/json` sowie ein Antwort-Topic festlegen. Das Ablaufintervall beginnt mit der Veröffentlichung des Last Will. Ein leeres Feld sendet kein Ablaufintervall, `0` steht für sofortigen Ablauf. Korrelationsdaten werden als Hexadezimalbytes eingetragen, etwa `00ff`. Benutzereigenschaften stehen als Liste aus Name und Wert zur Verfügung. Derselbe Name kann mehrfach vorkommen.

Beim geordneten Trennen, etwa beim Deaktivieren des Sockets, sendet der Klient ein reguläres MQTT-DISCONNECT. Der Broker verwirft den Last Will dieser Verbindung. [MQTT-5-Spezifikation](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

### Abonnements aus Skripten ändern

```php
$packetId = MOSQ5_Subscribe($instanceID, 'haus/sensor/#', 1, false);
$result = MOSQ5_GetSubscriptionConfirmation($instanceID, $packetId);

// Bei Bedarf später abmelden.
$packetId = MOSQ5_Unsubscribe($instanceID, 'haus/sensor/#');
```

`MOSQ5_SubscribeWithOptions($instanceID, $topic, $qos, $noLocal, $retainAsPublished, $retainHandling, $subscriptionIdentifier)` erlaubt zusätzliche Einstellungen. Zum Beispiel übernimmt `MOSQ5_SubscribeWithOptions($instanceID, 'haus/sensor/#', 1, false, true, 2, 321)` das Retain-Flag, überspringt bereits gespeicherte Nachrichten und verwendet die Kennung `321`.

Rufe die Funktionen bei verbundenem Klienten auf. Jede Änderung liefert eine MQTT-Paket-ID zurück. Frage nach der Broker-Antwort mit dieser ID die Bestätigung ab. Sie enthält `PacketId`, `Operation` (`subscribe` oder `unsubscribe`), `Topic` und `ReasonCode`. Ein Reason Code ab `128` steht für eine Ablehnung. Ein leeres Ergebnis kann bedeuten, dass die Bestätigung noch aussteht. Abfragbar sind die letzten 64 Bestätigungen der aktuellen Verbindung.

Die vom Transport angenommenen Änderungen überlagern die Abonnements aus der Instanzkonfiguration. Dazu gehören auch Abmeldungen eines dort eingetragenen Filters. Die Änderungen bleiben bei Wiederverbindungen erhalten. Ein Broker-Fehler ist in der Bestätigung sichtbar. Der Klient behält den gewünschten Filter bis zur nächsten Skriptänderung oder bis zum erneuten Anwenden der Instanzkonfiguration. Beim Symcon-Neustart gelten wieder die gespeicherten Abonnements.

### Bestehende Instanzen umstellen

Beim Wechsel vom kombinierten Paket **Mosquitto Broker** zu **MQTT5Klient** lege wegen der neuen Modul-GUIDs beide Instanzen neu an. [Anleitung zum Paketwechsel](../README.md#umstieg-vom-bisherigen-paket)

Innerhalb von **MQTT5Klient** kannst du für einen bestehenden Klienten das Gateway wechseln. Öffne die vorhandene Klienteninstanz und wähle unter **Gateway** einen **MQTT 5 Socket**. Wenn du dabei einen neuen Socket anlegst, schlägt Symcon die bisherigen Host-, Port- und TLS-Einstellungen des Klienten vor. Prüfe die Werte, trage bei Bedarf das Passwort des privaten TLS-Schlüssels erneut ein und aktiviere den Socket. MQTT-Zugangsdaten, Client-ID und Abonnements bleiben im Klienten gespeichert.

Wenn deine Installation noch einen nativen **Client Socket** aus einer älteren Entwicklungsversion verwendet, übertrage dessen Verbindungsdaten in den **MQTT 5 Socket**.

## Nachrichten senden und auswerten

Über **MQTT-Nachricht senden** lassen sich Textnachrichten mit QoS und Retain an ein Topic senden. PHP-Skripte können zusätzlich binäre Nutzdaten und MQTT‑5-Eigenschaften übergeben.

```php
$properties = json_encode([
    'ContentType' => 'application/json',
    'ResponseTopic' => 'haus/antwort',
    'CorrelationData' => base64_encode("request-42"),
    'UserProperties' => [['quelle', 'symcon'], ['quelle', 'automationen']]
], JSON_THROW_ON_ERROR);
MOSQ5_Publish($instanceID, 'haus/anfrage', '{"status":true}', 1, false, $properties);
```

Unterstützte Eigenschaften beim Senden sind `PayloadFormatIndicator`, `MessageExpiryInterval`, `ContentType`, `ResponseTopic`, `CorrelationData` und `UserProperties`. Eigenschaften ohne Werte übergibst du als `{}`. `CorrelationData` wird als Base64 übergeben. `UserProperties` ist eine Liste aus Name-Wert-Paaren. Damit bleiben auch gleichnamige Einträge erhalten.

- **Letzte Nachricht** enthält `Topic`, `QoS`, `Retain`, `Duplicate`, `Properties` und `ReceivedAt`. Text und JSON stehen als UTF‑8-String in `Payload`. Binäre Nutzdaten stehen in `PayloadHex` und lassen sich mit `hex2bin()` zurückwandeln. Skripte und Module, die bisher `PayloadBase64` ausgewertet haben, müssen das passende neue Feld lesen. Die DataID `{8EF6815F-42F3-4259-8D45-85C1DCDB028E}` enthält dieselben Felder. Erreicht das JSON die Symcon-Stringgrenze von 1 MiB, erhält ein verbundenes Modul die vollständige Nachricht und die Statusvariable behält ihren letzten Wert.

  **Letzte Nachricht aktualisieren** ist auch bei bestehenden Instanzen standardmäßig eingeschaltet. Mit **Topic-Filter für Letzte Nachricht** kannst du die Anzeige auf einen MQTT-Filter mit `+` oder `#` begrenzen, etwa `zigbee2mqtt/+/state`. Ein leeres Feld erfasst alle empfangenen Topics. Gemeinsame Abonnements (`$share/…`) stehen unter **Abonnements** zur Verfügung. Beim Abschalten bleibt der zuletzt gespeicherte Wert erhalten. Geräte und der Debug erhalten weiterhin alle Nachrichten aus den Abonnements. Die Einstellungen wirken sich auch auf Skripte und Ereignisse aus, die diese Variable nutzen, sowie auf die Topic-Stichproben der Lastanalyse.
- Für Kindmodule mit der nativen MQTT-Datenschnittstelle unterstützt der Splitter die Symcon-Datenpakete für PUBLISH in beiden Richtungen. Dieses Format überträgt binäre Nutzdaten als Hex im Feld `Payload`. Module mit einer fest vorgegebenen Gateway-Liste müssen den **MQTT 5 Client** als Gateway zulassen.
- **Abo-Bestätigungen** zeigt die MQTT‑5-Reason-Codes nach Topic-Filter. Die Werte 0, 1 und 2 geben die vom Broker zugewiesene QoS-Stufe an.
- **Sendebestätigung** zeigt bei QoS 1 und 2 die Paket-ID und den MQTT‑5-Reason-Code. `MOSQ5_Publish` gibt diese Paket-ID zurück. Bei QoS 0 liefert die Funktion 0 zurück.

Für parallele Sendungen verwenden PHP-Skripte bei QoS 1 oder 2 `MOSQ5_PublishTracked($instanceID, $topic, $payload, $qos, $retain, $properties)`. Die Funktion liefert eine eindeutige Referenz zur späteren Abfrage mit `MOSQ5_GetPublishConfirmation($instanceID, $reference)`. Das Ergebnis enthält `PacketId` und `ReasonCode`. Ein leeres Array bedeutet, dass für die Referenz aktuell keine Bestätigung vorliegt. Die letzten 512 abgeschlossenen Bestätigungen sind bis zu fünf Minuten verfügbar. Beim Verbindungswechsel bleibt eine bereits eingegangene Bestätigung über ihre Referenz abrufbar.

`MOSQ5_GetBrokerCapabilities($instanceID)` liefert bei aktiver MQTT-Verbindung `MaximumQoS`, `MaximumPacketSize` (Bytes oder `null`, wenn der Broker keine Grenze meldet), `ReceiveMaximum` und `RetainAvailable`. Ohne aktive MQTT-Verbindung liefert die Funktion ein leeres Array.

**Veraltet, in 1.x weiterhin verfügbar.** `MOSQ5_GetZigbeeBridgeTopics($instanceID)` liefert die als online gemeldeten, einstufigen Zigbee2MQTT-Basistopics der aktuellen Sitzung. Dafür muss ein vorhandenes Abonnement die jeweiligen `<Basistopic>/bridge/state`-Meldungen empfangen. Nach dem Start einer neuen Sitzung liefern gespeicherte Statusmeldungen die Liste erneut. Pro Client werden bis zu 256 Einträge gehalten.

Bestehende Skripte können die Funktion weiter aufrufen. Für neue Skripte registrieren Sie mit `MOSQ5_RegisterTopicObserver` einen Filter und lesen mit `MOSQ5_GetTopicObserverSnapshot` die verfügbaren Meldungen. Für Zigbee2MQTT lautet der Filter `+/bridge/state`. Die Anwendung wertet den Status selbst aus. Die aktuelle Zigbee2MQTT-Discovery übernimmt dies automatisch. Eine Entfernung der alten Funktion kommt frühestens in einer angekündigten Hauptversion infrage.

### Lokale Nachrichtenbeobachtung

Ein Skript oder Modul kann sich die letzte passende Nachricht je Topic merken lassen. Der Klient verwendet ausschließlich Nachrichten, die er ohnehin erhält. Die Registrierung erzeugt kein neues Abonnement und holt keine älteren Nachrichten vom Broker ab.

```php
$name = 'example.temperature';
if (MOSQ5_RegisterTopicObserver($instanceID, $name, 'room/+/temperature')) {
    foreach (MOSQ5_GetObservedMessages($instanceID, $name) as $message) {
        $topic = $message['Topic'];
        $payload = hex2bin($message['PayloadHex']);
    }
}
```

- `MOSQ5_RegisterTopicObserver($instanceID, $name, $filter)` liefert bei Erfolg `true`. Wählen Sie pro Anwendung einen eigenen Namen mit 1 bis 64 Zeichen aus Buchstaben (ASCII), Ziffern, Punkt, Doppelpunkt, Unterstrich oder Bindestrich. Derselbe Name mit demselben Filter behält die Werte. Ein Filterwechsel beginnt eine neue Beobachtung. Ungültige Angaben oder fehlender Platz ergeben `false`. Bei einem gemeinsamen Abonnement zählt der Filter hinter dem Gruppennamen.
- `MOSQ5_GetObservedMessages($instanceID, $name)` liefert eine Liste mit `Topic`, `PayloadHex`, `QoS`, `Retain` und `ExpiresAt` (Unix-Zeit in Sekunden, 0 bedeutet unbegrenzt). Auch leere Nutzdaten erscheinen in der Liste. Offline, bei unbekanntem Namen oder ohne gültige Meldung ist die Liste leer.
- `MOSQ5_GetTopicObserverSnapshot($instanceID, $name)` liefert dasselbe Format. Diese Abfrage berücksichtigt zusätzlich passende Meldungen, die bereits vor der Registrierung durch andere Beobachter desselben Klienten im Speicher liegen. Pro Topic erscheint höchstens ein Eintrag. Der Aufruf ändert weder den Beobachtungsbeginn noch die Abonnements. Ohne Registrierung, während einer Unterbrechung oder ohne passende Meldung ist das Ergebnis leer. Die Abfrage kann beim Broker gespeicherte, lokal noch nicht empfangene Meldungen nicht nachladen.
- `MOSQ5_UnregisterTopicObserver($instanceID, $name)` entfernt eine Registrierung und liefert `true`, wenn sie vorhanden war.

Pro Client teilen sich höchstens 16 Beobachter 128 KiB für Filter und weitere 128 KiB für bis zu 256 Nachrichten einschließlich der Hex-Darstellung und Metadaten. Bei Platzbedarf entfallen die ältesten Einträge. Übergroße oder abgelaufene Nachrichten verdrängen den vorherigen Wert desselben Topics. Die normale Weiterleitung bleibt erhalten.

In 1.x hält der Klient die bisherigen Statusmeldungen für ältere Aufrufer separat vor. Sie belegen keinen der 16 Plätze. Auch diese Nachrichten stehen einem passenden Filter über `MOSQ5_GetTopicObserverSnapshot` zur Verfügung.

Eine fortgesetzte MQTT-Sitzung behält die Einträge. Eine neue Sitzung beginnt mit leeren Nachrichtenlisten. Nach einem Symcon-Neustart registriert die Anwendung ihre Filter erneut. Zigbee2MQTT erledigt dies automatisch.

### Sendestatus

Mit `MOSQ5_GetPublishStatus($instanceID, $reference)` können Skripte die nächste Aktion vom Feld `Status` abhängig machen.

| `Status` | Bedeutung | Zusätzliche Felder |
| --- | --- | --- |
| `pending` | Die abschließende Broker-Bestätigung steht aus. Bei QoS 2 wartet der Klient nach einem erfolgreichen PUBREC auf PUBCOMP. Der Status gilt auch während einer Unterbrechung, solange der Klient die Sitzung noch fortsetzen kann. | `PacketId` |
| `confirmed` | Der Broker hat die Veröffentlichung bestätigt. Dazu zählt auch der Reason-Code `0x10`, wenn keine Abonnenten zum Topic passen. | `PacketId`, `ReasonCode` |
| `rejected` | Der Broker hat einen MQTT-Reason-Code ab `0x80` zurückgegeben. | `PacketId`, `ReasonCode` |
| `aborted` | Die Sitzung endete vor der abschließenden Bestätigung. Ob der Broker die Nachricht zuvor verarbeitet hat, bleibt offen. | `PacketId` |
| `expired` | Die Referenz ist noch bekannt. Die fünfminütige Ergebnisfrist ist abgelaufen. | |
| `unknown` | Für die Referenz ist kein Eintrag vorhanden, etwa nach einem Symcon-Neustart oder wenn neuere Ergebnisse sie verdrängt haben. | |

Der Klient hält bis zu 512 Broker-Bestätigungen und 512 Abbrüche im Instanzpuffer. Nach fünf Minuten liefert die Statusabfrage `expired`, solange die Referenz noch im Puffer steht. Abbrüche belegen keinen Platz im Puffer für Broker-Bestätigungen.

Der Empfang unterstützt MQTT-Pakete bis 1 MiB. Der I/O-Sendepuffer nimmt insgesamt bis zu 240 KiB MQTT-Paketdaten auf. Die MQTT-Zugangsdaten sind Bestandteil der Instanzeinstellungen und damit der Datensicherung.

Das vom Broker in CONNACK angekündigte Paketlimit gilt pro ausgehendem MQTT-Paket und wird bei jeder Verbindung neu ausgehandelt. Überschreitet ein Sendeauftrag oder eine Änderung der Abonnements das Limit, meldet der Klient den Fehler. Passt ein erforderliches Steuerpaket oder ein Paket aus der bisherigen Sitzung nicht in das Limit, schließt der Klient die Verbindung. Passt bei einem geplanten Verbindungsende selbst das zwei Byte lange MQTT-DISCONNECT nicht, schließt der Socket die TCP- oder TLS-Verbindung direkt. Der Broker kann dann den Last Will veröffentlichen. [MQTT-5-Spezifikation](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

Erkennt der Klient ein ungültiges MQTT-Paket, zeigt **Verbindung** den Fehler mit MQTT-Grundcode. Der Socket sendet den Grund per `DISCONNECT`, sofern die Verbindung noch offen ist und das Paket in das Broker-Limit passt. Anschließend versucht er, die Verbindung wieder aufzubauen. Eine gültige Ablehnung einer Nachricht oder eines Abonnements bleibt als Ergebnis des jeweiligen Auftrags abrufbar.

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](../LICENSE).

## Spenden

In der Instanzkonfiguration öffnet das PayPal-Logo unter **Spenden / Schenkung** die PayPal.Me-Seite des Autors.

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://www.paypal.me/BurkhardKneiseler)
