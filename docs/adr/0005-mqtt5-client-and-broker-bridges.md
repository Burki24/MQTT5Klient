# MQTT‑5-Klient und native Broker-Bridges

## Kontext

Z2M-Automations arbeitet mit mehreren vorhandenen MQTT-Brokern. Die Mosquitto-Bibliothek soll zwei verwaltete Broker direkt koppeln und den vollständigen Kommunikationsweg zwischen Symcon und seinem Broker im MQTT‑5-Protokoll halten. Zielplattform ist Symcon 9.0.

## Entscheidung

- Das eigenständige Modul `Mqtt5Client` verarbeitet MQTT‑5-Pakete in PHP. Es verwendet den Client Socket aus Symcon 9.0 für TCP und TLS. Verbindungen starten als neue MQTT-Sitzungen. Die Instanz speichert die Abonnements und richtet sie nach dem Wiederverbinden ein.
- Die Broker-Instanz rendert die Regeln in die bestehende Mosquitto-Konfigurationsdatei. Pro Zielverbindung gibt es einen nativen Bridge-Block mit `bridge_protocol_version mqttv50`. Start, Rollback, Autostart und Wartung verwenden den bestehenden Broker-Lebenszyklus.
- Für eine lokale Broker-Kopplung verwendet die Bridge die Loopback-Adresse und den Port der zweiten Instanz. Je nach Topic wird in eine oder beide Richtungen weitergeleitet.
- Bridge-Zielpasswörter stehen in den Symcon-Attributen und in der geschützten Mosquitto-Konfiguration. Das Vollbackup umfasst beide Ablagen. In Diagnose- und Statusdaten erscheinen nur die Brokerzustände und MQTT-Reason-Codes.
