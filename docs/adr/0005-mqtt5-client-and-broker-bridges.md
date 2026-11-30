# MQTT‑5-Klient und native Broker-Bridges

## Kontext

Z2M-Automations arbeitet mit mehreren vorhandenen MQTT-Brokern. Die Mosquitto-Bibliothek soll zwei verwaltete Broker direkt koppeln und den vollständigen Kommunikationsweg zwischen Symcon und seinem Broker im MQTT‑5-Protokoll halten. Zielplattform ist Symcon 9.0.

Der native Client Socket übernimmt beim automatischen Neuverbinden unter Symcon 9.0 vorgemerkte Änderungen an seiner Konfiguration. In der Test-VM war das auch ohne Beteiligung des MQTT‑5-Klienten reproduzierbar.

## Entscheidung

- Das eigenständige Modul **MQTT 5 Client** verarbeitet MQTT‑5-Pakete in PHP und hält pro aktivierter Instanz einen TCP- oder TLS-Stream in einem Symcon-Skriptthread. Das Modul verwaltet seine Einstellungen in der eigenen Instanz. Ein Wechsel der Einstellungen beendet den bisherigen Stream. Neue Verbindungen beginnen mit einer neuen MQTT-Sitzung und den gespeicherten Abonnements.
- Außerhalb einer verbundenen MQTT-Sitzung meldet die Instanz den Symcon-Status **Inaktiv** und zeigt Fehler in **Verbindung** an. So bleibt der Wiederaufbau beim Transport des Moduls und Event Control übernimmt keine vorgemerkten Änderungen über die automatische Fehlerbehandlung.
- Die Broker-Instanz rendert die Regeln in die bestehende Mosquitto-Konfigurationsdatei. Pro Zielverbindung gibt es einen nativen Bridge-Block mit `bridge_protocol_version mqttv50`. Start, Rollback, Autostart und Wartung verwenden den bestehenden Broker-Lebenszyklus.
- Für eine lokale Broker-Kopplung verwendet die Bridge die Loopback-Adresse und den Port der zweiten Instanz. Je nach Topic wird in eine oder beide Richtungen weitergeleitet.
- Bridge-Zielpasswörter stehen in den Symcon-Attributen und in der geschützten Mosquitto-Konfiguration. Das Vollbackup umfasst beide Ablagen. In Diagnose- und Statusdaten erscheinen nur die Brokerzustände und MQTT-Reason-Codes.
