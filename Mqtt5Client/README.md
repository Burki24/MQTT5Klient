# MQTT 5 Client

Der MQTT‑5-Klient sendet und empfängt Nachrichten direkt in Symcon. Die Instanz benötigt Symcon ab 9.0 und pro Verbindung einen eigenen **Client Socket**. Der Client Socket übernimmt TCP und bei Bedarf TLS. Die MQTT‑5-Sitzung führt das Modul.

## Einrichtung

1. Lege eine Instanz **MQTT 5 Client** an. Öffne den zugeordneten **Client Socket** und trage Host und Port des Brokers ein. Für einen lokalen Mosquitto-Broker sind das standardmäßig `127.0.0.1` und `1883`. Aktiviere TLS im Client Socket, wenn der Zielbroker es verwendet. Öffne den Socket und übernimm die Einstellungen.
2. Trage im MQTT‑5-Klienten bei Bedarf die Zugangsdaten ein. Wenn die Client-ID leer bleibt, erzeugt die Instanz eine eigene.
3. Füge unter **Abonnements** je Topic-Filter eine Zeile hinzu und wähle QoS 0, 1 oder 2. **Eigene Nachrichten ausblenden** aktiviert die MQTT‑5-Option *No Local* für dieses Abonnement.
4. Aktiviere den Klienten und übernimm die Änderungen. Die Variable **Verbindung** zeigt den Sitzungsstatus. Nach einer Unterbrechung verbindet sich der Klient erneut und abonniert die Filter wieder.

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

- **Letzte Nachricht** enthält ein JSON-Objekt mit `Topic`, `PayloadBase64`, `QoS`, `Retain`, `Duplicate`, `Properties` und `ReceivedAt`. Der Base64-Payload lässt sich mit `base64_decode($message['PayloadBase64'], true)` in Text oder Binärdaten zurückwandeln. Ein Symcon-Ereignis bei Variablenaktualisierung oder ein verbundenes Modul kann die Nachrichten verarbeiten. Das Datenpaket für untergeordnete Module verwendet die DataID `{8EF6815F-42F3-4259-8D45-85C1DCDB028E}` und dieselben Felder.
- **Abo-Bestätigungen** zeigt die MQTT‑5-Reason-Codes nach Topic-Filter. Die Werte 0, 1 und 2 geben die vom Broker zugewiesene QoS-Stufe an.
- **Sendebestätigung** zeigt bei QoS 1 und 2 die Paket-ID und den MQTT‑5-Reason-Code. `MOSQ5_Publish` gibt diese Paket-ID zurück. Bei QoS 0 liefert die Funktion 0 zurück.

Der Klient startet bei jeder Verbindung mit einer neuen Sitzung. Nachrichten und Bestätigungen, die bei einem Verbindungsabbruch noch ausstehen, werden über diese Sitzungsgrenze hinweg verworfen. Der Klient unterstützt Pakete bis 1 MiB und die Anmeldung mit Benutzername und Passwort. Erweiterte Authentifizierung, Topic Aliases und Last Will sind in dieser Ausbaustufe nicht verfügbar. Die in Symcon hinterlegten Zugangsdaten sind Bestandteil der Instanzeinstellungen und damit der Datensicherung.

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](../LICENSE).
