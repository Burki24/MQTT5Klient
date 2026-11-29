# ADR 0003 – Lokale Mosquitto-Installation auf SymOS

## Kontext

SymOS ist das Betriebssystem der SymBox. Die Instanz soll auf `arm64` denselben Konsolenablauf wie auf dem Raspberry Pi anbieten. Im öffentlich angebotenen Recovery-Image mit SymOS 7.1 sind `/bin/sh`, `/bin/tar` und `/bin/kill` als BusyBox-Applets vorhanden. Das lokale Konto `nobody` ist eingetragen. `getent` fehlt.

## Entscheidung

Die Plattformkennung `SymBox` zusammen mit der Symcon-Architektur `arm64` verwendet den [Linux-Broker](../../MosquittoBroker/LinuxBroker.php). Dieser verwendet die geprüften Schichten des offiziellen Mosquitto-Images und den enthaltenen musl-Loader. PHP dekomprimiert die Schichten vor der Extraktion, weil das `tar`-Applet im Recovery-Image die Option `--gzip` nicht unterstützt. Falls der Dienst als Root läuft, werden UID und GID von `nobody` aus `/etc/passwd` gelesen, das auch der Broker über musl verwendet.

Der Broker verwendet das Symcon-Datenverzeichnis für Laufzeit, Konfiguration, Zugangsdaten und MQTT-Persistenz. Start und Stopp werden über dieselben Instanzaktionen und Kernel-Nachrichten wie beim Raspberry Pi abgewickelt.

## Prüfung

Der ARM64-Integrationstest testet die Auswahl der Plattform und den echten Brokerprozess mit SymconStubs. Die Prüfung auf einer physischen SymBox unter SymOS 9 umfasst zusätzlich die Konsolenaktionen, das Dienstkonto und den Autostart nach einem Dienstneustart.

[SymBox Recovery Tool](https://www.symcon.de/de/downloads/#symbox) · [Symcon-Referenz für externe Prozesse](https://www.symcon.de/de/service/dokumentation/befehlsreferenz/ablaufsteuerung/ips-execute/)
