# ADR 0002 – Lokale Mosquitto-Installation auf dem Raspberry Pi

## Kontext

Raspberry Pi OS und Symcon sind als `arm64` und bis Symcon 9.1 als `armhf` verfügbar. Die Installationsaktion der Instanz soll für beide Plattformen denselben Broker bereitstellen.

## Entscheidung

Das Modul wählt das Paket nach der von Symcon gemeldeten Architektur aus. Es lädt zwei festgelegte Schichten des offiziellen Mosquitto-Images für diese Architektur. Nach Prüfung der SHA-256-Prüfsummen entpackt es nur die benötigten Dateien und startet Mosquitto über den zugehörigen dynamischen Loader im Instanzverzeichnis. Die ausgewählten Bibliotheken ergeben sich aus den ELF-Abhängigkeiten der Broker-Binärdatei, des Passwortwerkzeugs und des Passwort-Plugins.

Die Laufzeit liegt je nach Architektur getrennt unter `runtime-arm64` oder `runtime-armhf`. Konfiguration, Passwortdatei und das Verzeichnis für persistierte MQTT-Daten haben unter Raspberry Pi OS architekturunabhängige Pfade.

Wenn Symcon als Root läuft, wechselt der Broker zum vorhandenen Benutzer `nobody`. Der Broker braucht Lesezugriff auf seine Laufzeit und die gehashte Passwortdatei und Schreibzugriff auf sein Datenverzeichnis. Der Symcon-Dienst verwaltet die übrigen Dateien.

Der Stopp prüft die PID zusammen mit der vollständigen Kommandozeile, die den absoluten Broker-Pfad der Instanz enthält. Der Autostart wird wie unter Windows über die Startnachricht des Symcon-Kernels ausgelöst.

## Alternativen

Eine Installation über APT würde die Systempakete und möglicherweise einen zusätzlichen Systemdienst verändern. Die eingebundenen Laufzeitdateien geben jeder Modulinstanz einen eigenen Broker mit festgelegter Version.

## Folgen

Bei einem Versionswechsel werden die Hashes und ELF-Abhängigkeiten für beide Architekturen anhand des offiziellen Images neu bestimmt. Der Paketdienst muss bei der Installation erreichbar sein. Ein Broker, der seine Root-Rechte abgibt, verwendet einen Port ab 1024.

[Offizielles Mosquitto-Image](https://hub.docker.com/_/eclipse-mosquitto) · [Docker Registry](https://docs.docker.com/reference/api/registry/latest/)
