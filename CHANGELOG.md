# Unveröffentlicht

## Neu

- Die Konsole kann Mosquitto reparieren und auf eine neuere geprüfte Version aktualisieren. Bei einem fehlgeschlagenen Start stellt das Modul die bisherige Broker-Version und MQTT-Datenbank wieder her.
- Die Betriebsübersicht zeigt die Mosquitto-Version und den gespeicherten Autostart. Der MQTT-Verbindungstest unterscheidet einen nicht erreichbaren Port von einer abgelehnten Anmeldung.
- Die Instanz **Mosquitto Broker** installiert unter Windows x64 einen lokalen MQTT-Broker und verwaltet Port, Netzwerkzugriff, Zugangsdaten, Start, Stopp und Autostart direkt aus der Symcon-Konsole.
- Dieselbe Instanz kann Mosquitto auch auf Raspberry Pi OS mit `arm64` oder `armhf` installieren, konfigurieren und beim Start des Symcon-Dienstes automatisch starten.
- Auf einer SymBox mit `arm64` lässt sich Mosquitto ebenfalls direkt aus der Symcon-Konsole installieren, konfigurieren, starten und stoppen. Autostart ist über die Instanz einstellbar.
- Die Konsole installiert und startet Mosquitto mit einer Aktion, schlägt bei einem nicht verfügbaren MQTT-Port eine Alternative vor und zeigt die tatsächlich aktiven Anschlussdaten an.
- Der Modulquellcode steht unter der PolyForm Noncommercial License 1.0.0.
