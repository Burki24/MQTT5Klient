# ADR 0004 – Broker-Laufzeit reparieren und aktualisieren

## Entscheidung

Das Modul verwendet bei Installation und Wartung dasselbe plattformspezifische Paket mit festgelegter Version und geprüften SHA-256-Hashes. Reparieren ersetzt eine unvollständige oder bereits aktuelle Laufzeit. Aktualisieren ist für eine ältere verwaltete Laufzeit verfügbar.

Das Modul entpackt und prüft das Paket im Instanzverzeichnis. Ein laufender Broker wird erst für den Wechsel geordnet gestoppt. Dadurch kann Mosquitto seine persistierten Daten vor der Sicherung schreiben.

Die Sicherung umfasst die angewendete Konfiguration und die MQTT-Datenbank. Einstellungen in Symcon und die Zugangsdaten bleiben an ihren bisherigen Orten. Das alte Laufzeitverzeichnis kommt zusammen mit der Sicherung in ein festes Wartungsverzeichnis. Auf Linux behalten gesicherte Dateien ihren Besitzer, ihre Gruppe und ihren Modus.

Beim Aktualisieren startet das Modul den neueren Broker. Verwendet wird die zuletzt angewendete Konfiguration oder, falls keine vorliegt, die gespeicherte Instanzkonfiguration. Beim Reparieren startet das Modul den Broker erneut, wenn er zuvor lief. Der Wechsel gilt als abgeschlossen, sobald das Wartungsverzeichnis nach der Prüfung atomar aus dem Wiederherstellungspfad verschoben ist.

Bei einem Startfehler stellt der Broker die Datenbank, die angewendete Konfiguration und die vorige Laufzeit wieder her. Die bisherige Version wird mit dem bisherigen Port erneut gestartet. Nach einem unterbrochenen Wechsel stellt die nächste Modulaktion zuerst den bisherigen Stand wieder her. Beim Kernelstart gilt anschließend die gespeicherte Autostart-Einstellung.
