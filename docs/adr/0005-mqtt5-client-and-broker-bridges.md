# MQTT‑5-Klient und native Broker-Bridges

## Kontext

Z2M-Automations arbeitet mit mehreren vorhandenen MQTT-Brokern. Die Mosquitto-Bibliothek soll zwei verwaltete Broker direkt koppeln und den vollständigen Kommunikationsweg zwischen Symcon und seinem Broker im MQTT‑5-Protokoll halten. Zielplattform ist Symcon 9.0.

Der native Client Socket übernimmt beim automatischen Neuverbinden unter Symcon 9.0 vorgemerkte Änderungen an seiner Konfiguration. In der Test-VM war das auch ohne Beteiligung des MQTT‑5-Klienten reproduzierbar.

## Entscheidung

- **MQTT 5 Socket** startet pro Verbindung einen lokalen TCP/TLS-Transportprozess, der fragmentierte Frames zusammensetzt. Symcon steuert den Prozess in kurzen Timeraufrufen über einen dynamischen Loopback-Port mit einem zufälligen Zugriffstoken. Bleiben die Abrufe aus, beendet sich der Prozess selbst. **MQTT 5 Client** ist der Splitter und verarbeitet MQTT‑5-Sitzung, Zugangsdaten, Abonnements, QoS und Eigenschaften. Beide Instanzen kommunizieren über den Symcon-Datenfluss. Neue Verbindungen beginnen mit einer neuen MQTT-Sitzung und den gespeicherten Abonnements.
- Für eingehendes QoS 2 hält das I/O den unveränderten Frame bis zu dessen Freigabe durch den Splitter. Der Splitter speichert nur die Paketkennung und den restlichen Protokollzustand in seinem Instanzpuffer. Je Verbindung sind höchstens acht unbestätigte eingehende Nachrichten erlaubt.
- Der Socket verbindet sich nach einem Ausfall mit der angewendeten Konfiguration erneut. Außerhalb einer verbundenen MQTT-Sitzung zeigt der Klient den Status **Inaktiv** und die Ursache in **Verbindung** an. Die letzten Unterbrechungsdaten bleiben nach erfolgreichem Sitzungsaufbau sichtbar. Bei bestehenden Klienten schlägt die Konsole die früheren Verbindungseinstellungen bei der Anlage eines neuen Sockets vor.
- Der Klient liefert Text und JSON als UTF‑8 in `Payload`. Für Binärdaten steht `PayloadHex` bereit. Zur Interoperabilität mit nativen MQTT-Kindmodulen bietet der Splitter zusätzlich die Symcon-PUBLISH-Datenpakete mit Hex-Nutzdaten an.
- Für auftragsbezogene Bestätigungen stellt der Splitter neben dem nativen Datenfluss die PHP-Funktionen `MOSQ5_PublishTracked` und `MOSQ5_GetPublishConfirmation` bereit. Der Splitter ordnet die Bestätigung der beim Senden erzeugten Referenz zu und hält die letzten Ergebnisse begrenzt im Instanzpuffer. Die Referenz bleibt eindeutig, wenn eine neue MQTT-Sitzung dieselbe Paket-ID vergibt. Zigbee2MQTT verwendet seine eigene Transaktions-ID für die Antwort auf den Auftrag.
- `MOSQ5_GetBrokerCapabilities` gibt die für den Versand relevanten CONNACK-Grenzen der aktuellen Verbindung frei. Aufrufer können Konfigurationskonflikte anzeigen. Der Splitter setzt die Grenzen beim Publizieren durch.
- `MOSQ5_GetZigbeeBridgeTopics` gibt der Zigbee2MQTT-Discovery einen begrenzten, sitzungsbezogenen Index der über bestehende Abonnements empfangenen Online-Meldungen. Die Abfrage baut keine zusätzliche Broker-Verbindung auf.
- Die Broker-Instanz rendert die Regeln in die bestehende Mosquitto-Konfigurationsdatei. Pro Zielverbindung gibt es einen nativen Bridge-Block mit `bridge_protocol_version mqttv50`. Start, Rollback, Autostart und Wartung verwenden den bestehenden Broker-Lebenszyklus.
- Für eine lokale Broker-Kopplung verwendet die Bridge die Loopback-Adresse und den Port der zweiten Instanz. Je nach Topic wird in eine oder beide Richtungen weitergeleitet.
- Bridge-Zielpasswörter stehen in den Symcon-Attributen und in der geschützten Mosquitto-Konfiguration. Das Vollbackup umfasst beide Ablagen. In Diagnose- und Statusdaten erscheinen nur die Brokerzustände und MQTT-Reason-Codes.
