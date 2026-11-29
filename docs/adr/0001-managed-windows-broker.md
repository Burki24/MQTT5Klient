# ADR 0001 – Lokale Mosquitto-Installation unter Windows

## Kontext

Ein Symcon-Administrator soll Mosquitto über die Verwaltungskonsole bereitstellen können. Der offizielle Windows-Installer kann einen systemweiten Mosquitto-Dienst und weitere Einstellungen verändern.

## Entscheidung

Das Modul lädt eine festgelegte offizielle Mosquitto-Version und die benötigten 7-Zip-Dateien über HTTPS. Es prüft sämtliche Downloads per SHA-256 und entpackt eine feste Liste von Laufzeitdateien in einen temporären Ordner. Nach einem erfolgreichen Versionsaufruf übernimmt es die Dateien an ihren endgültigen Ort.

Die Broker-Dateien, Konfiguration und persistierten MQTT-Daten liegen im Datenordner der Instanz mit eigener Windows-Zugriffsliste. Windows PowerShell startet den Prozess im Hintergrund. Für den Stopp ermittelt das Modul den eigenen Prozess anhand des vollständigen Programmpfads und sendet Mosquitto das Shutdown-Signal. Beim Start prüft es, ob sich der Listener dem gestarteten Prozess zuordnen lässt.

## Alternativen

Eine Ausführung des offiziellen Installers würde den Zustand des Hosts außerhalb der Instanz beeinflussen. Ein bereits installierter Systemdienst würde eine gesonderte Einrichtung voraussetzen. Das Entpacken ermöglicht eine eigenständige Installation ohne Paketmanager oder Dienstregistrierung.

## Folgen

Versions- und Prüfsummenwechsel laufen über Änderungen im Modul. Beim Testen jeder neuen Windows-Version sind die Dateiliste, das Start- und Stoppverhalten und die Passwortdatei zu prüfen. Raspberry Pi und SymOS benötigen eigene Pakete und eine getrennt verifizierte Prozessverwaltung.

[Eclipse-Mosquitto-Installer](https://github.com/eclipse-mosquitto/mosquitto/blob/v2.1.4/installer/mosquitto.nsi) · [7-Zip 26.06](https://github.com/ip7z/7zip/releases/tag/26.06) · [Mosquitto Signal](https://mosquitto.org/man/mosquitto_signal-1.html)
