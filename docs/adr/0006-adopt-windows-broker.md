# Vorhandenen Mosquitto-Dienst unter Windows übernehmen

## Kontext

Die Übernahme soll Port, Zugangsdaten, MQTT-Daten und die vorhandene Laufzeit erhalten. Updates und Symcon-Vollbackups sollen wie bei einem neu installierten Broker funktionieren.

## Entscheidung

- Die Vorschau ist lesend. Sie prüft Dienstpfad, Version, Konfiguration und Datenpfade. Vor dem Start der Übernahme speichert der Anwender die erkannten Symcon-Instanzeinstellungen und bestätigt den Eingriff in den Windows-Dienst.
- Der erste unterstützte Fall ist der reguläre Mosquitto-2.1-Standarddienst unter Windows x64 mit einem IPv4-Listener, Standard-Passwortdatei oder lokalem anonymem Zugriff und integrierter Datei-Persistenz.
- Die Instanz kopiert die vollständige benötigte Laufzeit aus der vorhandenen Installation. Sie deaktiviert und stoppt den registrierten Windows-Dienst, kopiert nach dessen Ende die persistente Datenbank und startet den verwalteten Prozess am bisherigen Anschluss.
- Vor der Änderung am Windows-Dienst speichert die Instanz die ursprüngliche Startart und den Betriebszustand. Bei einem Fehler oder einer unterbrochenen Übernahme stellt sie den ursprünglichen Dienstzustand wieder her. Nach erfolgreicher Übernahme dient der bisherige Dienst mit seinen Dateien als Rückfall.
- Der neue Instanzordner ist danach die Quelle für Betrieb, Wartung und Vollbackup.
