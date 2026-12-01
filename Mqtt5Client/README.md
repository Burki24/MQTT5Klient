# MQTT 5 Client

Der MQTT‑5-Klient sendet und empfängt Nachrichten direkt in Symcon ab 9.0. Die Instanz verwaltet ihre TCP- oder TLS-Verbindung selbst.

## Einrichtung

1. Lege eine Instanz **MQTT 5 Client** an und trage Host und Port des Brokers dort ein. Für einen lokalen Mosquitto-Broker sind das normalerweise `127.0.0.1` und `1883`. Aktiviere TLS, wenn der Zielbroker es verwendet. Lass die Zertifikats- und Hostnamenprüfung aktiv. Für eine eigene Zertifizierungsstelle oder ein Klient-Zertifikat kannst du absolute Pfade zu lokal lesbaren PEM-Dateien eintragen.
2. Trage im MQTT‑5-Klienten bei Bedarf die Zugangsdaten ein. Wenn die Client-ID leer bleibt, erzeugt die Instanz eine eigene.
3. Füge unter **Abonnements** je Topic-Filter eine Zeile hinzu und wähle QoS 0, 1 oder 2. Der Filter `beispiel` empfängt nur Nachrichten auf genau diesem Topic. Mit `beispiel/#` empfängst du auch dessen Untertopics. Ein führender Schrägstrich gehört zum Topic und muss mit den gesendeten Topics übereinstimmen. **Eigene Nachrichten ausblenden** aktiviert die MQTT‑5-Option *No Local* für dieses Abonnement.
4. Aktiviere den Klienten und übernimm die Änderungen. Bis die MQTT-Sitzung steht, zeigt die Instanz den Status **Inaktiv**. Die Variable **Verbindung** zeigt den Sitzungsstatus und Fehlermeldungen. Nach einer Unterbrechung verbindet sich der Klient erneut und abonniert die Filter wieder. Jede aktivierte Instanz nutzt dafür einen Symcon-Skriptthread.

### Bestehende Instanzen umstellen

Übertrage Host, Port und TLS-Optionen einmalig aus dem bisherigen **Client Socket** in die Klienteninstanz. Für eigene Zertifikate und Schlüssel werden lokale PEM-Dateien verwendet. Wenn der bisherige Client Socket ausschließlich für diesen Klienten angelegt wurde, kannst du ihn anschließend manuell deaktivieren. MQTT-Zugangsdaten und Abonnements stehen weiterhin in der Klienteninstanz.

TLS-Dateipfade liegen in den Instanzeinstellungen. Lege die referenzierten Dateien im Symcon-Datenordner ab, wenn sie im Symcon-Vollbackup enthalten sein sollen.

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
