# Projektkontext

Die Bibliothek stellt eine Instanz bereit, die einen lokalen Eclipse-Mosquitto-Broker über die Symcon-Verwaltungskonsole installiert, konfiguriert und betreibt.

Die Bibliothek richtet sich an Symcon ab 9.0 mit PHP 8.5 auf Windows x64, Raspberry Pi OS mit `arm64` oder `armhf` sowie SymOS auf der SymBox mit `arm64`. Die Verwendung des nativen Symcon-MQTT-Clients ist unabhängig von der Bereitstellung des Brokers.

## Architektur

- [Modul](MosquittoBroker/module.php) bindet das Formular an `RequestAction`, serialisiert Aktionen und verwaltet Instanzstatus, Autostart und Timer.
- [Broker](MosquittoBroker/Broker.php) enthält den gemeinsamen Ablauf für Installation, Konfiguration und Zugangsdaten. Die Laufzeitdateien und Prozesse verwalten [Windows-Broker](MosquittoBroker/WindowsBroker.php) und [Linux-Broker](MosquittoBroker/LinuxBroker.php).
- `Port`, `AllowLan` und `AutoStart` sind persistente Symcon-Eigenschaften. Die Zugangsdaten werden über eine Formularaktion gesetzt. Der Broker legt nur den Passwort-Hash ab.
- Das Symcon-Attribut `ErrorHistory` verwaltet bis zu zehn Betriebsfehler je Instanz. Ein Vollbackup erfasst dieses Attribut und die Eigenschaften in `settings.json` sowie `credentials` und die Mosquitto-Datenbank im Instanzordner. Beim Linux-Start bereitet das Modul die Broker-Dateirechte auch nach einem ZIP-Restore erneut vor. Unter Windows setzt das Modul beim Symcon-Start und nach dem Broker-Stopp die Rechte für das Dienstkonto, `SYSTEM` und die lokale Administratorgruppe. Die beim Speichern erzeugte Passwort-Hashdatei erhält diese Rechte vor der Übernahme.
- Die Programmdaten liegen unter `MosquittoBroker/<Instanz-ID>` im Symcon-Datenverzeichnis. Der Ablagepfad grenzt auch die Prozessverwaltung auf diese Instanz ein.
- Die Architekturentscheidungen beschreiben die lokale Installation für [Windows](docs/adr/0001-managed-windows-broker.md), [Raspberry Pi](docs/adr/0002-managed-raspberry-pi-broker.md) und [SymOS](docs/adr/0003-managed-symos-broker.md) sowie die [Wartung der Broker-Laufzeit](docs/adr/0004-managed-broker-maintenance.md).

## Entwicklung und Prüfung

Die CI verwendet Symcon_ModuleCI v1.0.0. Die lokale Testgruppe startet über `php tests/run.php`. Unter Windows x64 und ARM-Linux umfasst sie einen Download und einen echten Broker auf dynamisch zugewiesenen Loopback-Ports. Die offiziellen SymconStubs werden für die Modulstruktur und die Strict-Schnittstelle genutzt.

`php tests/run.php --symbox` prüft auf ARM64-Linux dieselben Abläufe über die Plattformkennung `SymBox`. Der Praxistest unter SymOS 9 auf einer physischen SymBox steht aus.

Das Vollbackup wurde in isolierten VMs mit Symcon 9.0-830 für Raspberry Pi `arm64` und Symcon 9.0.0.969 für Windows x64 geprüft. `settings.json`, die Zugangsdaten und die MQTT-Datenbank waren beim Entpacken bytegleich. Der wiederhergestellte Broker startete automatisch, akzeptierte die vorhandenen Zugangsdaten und lieferte eine Retain-Nachricht sowie eine während einer getrennten persistenten MQTT-3.1.1-Sitzung gespeicherte QoS-1-Nachricht. Unter Windows erstellte ein erhöhtes Administratorkonto das ZIP nach dem Beenden des Symcon-Dienstes. Ein Standardkonto konnte nach dem Wiederanlauf die Hashdatei und Datenbank nicht öffnen. Der Schutz der Hashdatei wurde auch nach einem Restore mit ausgeschaltetem Broker-Autostart geprüft. Der Restore über die Backup-Oberfläche einer physischen SymBox steht aus.

### Automatische Versionsmetadaten

`dev` ist der Arbeitsbranch. `main` ist der stabile Branch. Bei einem GitHub-Push auf `dev` prüft der [Versionsworkflow](.github/workflows/update-library-metadata.yml) das Modul und leitet über die zentrale ModuleCI-Action `version`, `build` und `date` in `library.json` aus den Quellcommits ab. Die Versionsänderung landet als eigener Bot-Commit auf `dev`.

Nach der Einrichtung des GitHub-Repositories benötigt der Workflow die Actions-Variable `HELPER_SYNC_APP_CLIENT_ID` und das Actions-Secret `HELPER_SYNC_APP_PRIVATE_KEY`. Die GitHub App muss Zugriff auf dieses Repository und Schreibrechte für Contents haben.

Die offizielle Formular-, Modul- und Locale-Schemavalidierung ist anwendbar. Das öffentlich verfügbare Bibliotheksschema führt Kompatibilitätsversionen bis 6.2. Für die Bibliotheksstruktur mit Symcon 9.0 gilt deshalb zusätzlich der Validator aus SymconStubs.

Der Praxistest in Symcon 9 umfasst das Öffnen der Instanz, den Installations-Timer, Zugangsdaten im Popup, Speichern und Anwenden des Ports, Start und Stopp unter dem Symcon-Dienstkonto sowie Autostart und geordnetes Ende. Für Tests auf einer bestehenden Symcon-Instanz gilt die jeweils erteilte Freigabe.

Fehler beim Entpacken oder beim ersten Programmstart können auch durch fehlende Windows-Laufzeitbibliotheken oder lokale Richtlinien ausgelöst werden. Broker-Hilfsprogramme geben ihre Rohdaten bewusst nicht an das Symcon-Log weiter.
