# Vorhandenen Mosquitto-Dienst auf dem Raspberry Pi übernehmen

## Kontext

Die Übernahme soll einen vorhandenen Mosquitto-Dienst auf Raspberry Pi OS in der Symcon-Konsole nutzbar machen. Port, Anmeldung und persistente MQTT-Daten sollen erhalten bleiben. Der Raspberry Pi nutzt den Paketdienst `mosquitto.service` und bringt je nach Architektur eine andere Laufzeit als das von der Library verwendete Paket mit.

## Entscheidung

- Übernommen wird der reguläre Mosquitto‑2.0-Paketdienst mit passender ARM-Architektur, dem Standardpfad der Konfiguration und einem IPv4-Listener. Die Vorschau prüft den Dienst, die Listener und die unterstützten Konfigurationsoptionen. Die Passwortdatei, die integrierte Datenbank und die Programme werden beim bestätigten Wechsel kopiert.
- Die Instanz stoppt und maskiert `mosquitto.service`. Dadurch kann auch ein späterer Systemstart den bisherigen Dienst nicht parallel zum übernommenen Broker starten. Die ursprüngliche Paketinstallation und ihre Daten verbleiben als Rückfall. Bei einem Abbruch stellt der gespeicherte Dienstzustand Startart und laufenden Dienst wieder her.
- Der neue Instanzordner ist die Basis für Backup, Wiederherstellung und Wartung. Die kopierten Programme verwenden bis zum Update die installierten Systembibliotheken. Das erste Update auf das geprüfte Mosquitto-Paket der Library verwendet deren gebündelte Laufzeit.
- Die übernommenen Passwort-Hashes bleiben im bisherigen Dateiformat erhalten. Der konfigurierte `password_file`-Eintrag funktioniert im ursprünglichen Mosquitto 2.0 und in der geprüften Mosquitto‑2.1-Laufzeit.
