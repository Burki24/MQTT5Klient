# Mosquitto Broker

Die Instanz installiert und verwaltet einen lokalen Eclipse-Mosquitto-Broker für MQTT 5 und MQTT 3.1.1. Sie benötigt Symcon ab 9.0 auf Windows x64, Raspberry Pi OS ab Bookworm mit `arm64` oder `armhf` oder SymOS auf einer SymBox mit `arm64`. Symcon 9.1 ist die letzte Symcon-Version für `armhf`. [Symcon-Dokumentation zum Raspberry Pi](https://www.symcon.de/de/service/dokumentation/installation/raspberry-pi/)

## Einrichtung

1. Klicke auf **Mosquitto installieren und starten**. Mit den Voreinstellungen startet der Broker auf `127.0.0.1:1883`.
2. Falls der Port belegt ist, zeigt die Instanz einen verfügbaren Port an. Trage ihn ein, übernimm die Änderung und starte die Installation erneut. Mit **MQTT-Port prüfen** kannst du den eingetragenen Port vorab prüfen.
3. Lege für Geräte im lokalen Netzwerk unter **MQTT-Zugangsdaten festlegen** einen Benutzer an. Aktiviere anschließend **Verbindungen aus dem lokalen Netzwerk zulassen**, übernimm die Änderung und klicke auf **Starten / Konfiguration anwenden**.
4. Unter **Aktive MQTT-Anschlussdaten** findest du die Adresse und den Port, die der laufende Broker verwendet. Gespeicherte Änderungen erscheinen dort nach erfolgreichem Anwenden.

## Betrieb

- Die Betriebsübersicht zeigt die installierte Mosquitto-Version, die gespeicherte Autostart-Einstellung und die aktiven Anschlussdaten.
- **MQTT-Verbindung testen** verbindet sich vom Symcon-Server aus mit dem aktiven Broker. Gib für einen Test mit Anmeldung Benutzername und Passwort ein. Lasse beide Felder leer, um anonymen Zugriff zu testen. Das Ergebnis unterscheidet eine erfolgreiche Verbindung, einen nicht erreichbaren MQTT-Port und eine abgelehnte Anmeldung. Das Modul speichert das Testpasswort nicht.
- **MQTT-Zugangsdaten festlegen** speichert ein Benutzerkonto. Der Name darf bis zu 64 Zeichen aus Buchstaben, Ziffern und `_.@-` enthalten und beginnt ohne Bindestrich. Das Passwort besteht aus 12 bis 128 druckbaren ASCII-Zeichen ohne Leerzeichen am Anfang oder Ende. Solange kein Konto eingerichtet ist, erlaubt der Broker lokale Verbindungen ohne Anmeldung. Ein gespeichertes Konto gilt nach dem Anwenden auch für lokale Verbindungen.
- Mosquitto prüft beim Zustellen gespeicherter Retain-Nachrichten weiterhin die Berechtigung des ursprünglichen Absenders. Zuvor anonym gesendete Retain-Nachrichten können nach Aktivierung der Anmeldung ausbleiben. Der Absender kann sie mit dem neuen Konto erneut veröffentlichen. [Mosquitto-Konfiguration](https://mosquitto.org/man/mosquitto-conf-5.html)
- Mit aktiviertem LAN-Zugriff lauscht der Broker auf allen IPv4-Schnittstellen. Der MQTT-Port verwendet unverschlüsseltes TCP. Die Erreichbarkeit hängt von der Firewall des Systems ab.
- **Starten / Konfiguration anwenden** startet den Broker oder übernimmt gespeicherte Änderungen durch einen Neustart. Bei unveränderter Konfiguration läuft der Broker weiter.
- **Mosquitto beim Start von Symcon starten** aktiviert den Start beim Hochfahren des Symcon-Dienstes. Die Einstellung ist anfangs aus.
- Auf dem Raspberry Pi und der SymBox sind Ports von 1024 bis 65535 verfügbar. Die Installation benötigt Zugriff auf Docker Hub. Die Instanz lädt die Broker-Dateien von dort und betreibt Mosquitto als eigenen lokalen Prozess.
- **Stoppen** beendet den Broker geordnet. Ein manueller Stopp gilt bis zum nächsten manuellen Start oder bis zum nächsten Dienststart mit aktiviertem Autostart.
- **Status aktualisieren** prüft den aktuellen Prozesszustand. Bei einem Bibliotheksupdate über Module Control wird der Broker geordnet gestoppt. Anschließend kann er wieder gestartet werden.

## Wartung

- **Fehlerhistorie** zeigt bis zu zehn Betriebsfehler mit Zeit, Aktion und Meldung. Aufeinanderfolgende identische Meldungen erscheinen einmal. Die Historie wird in der Symcon-Instanz gespeichert.
- **Mosquitto reparieren** ersetzt beschädigte oder fehlende Programmdateien einer vorhandenen Installation durch das geprüfte Paket des Moduls.
- **Mosquitto aktualisieren** ist verfügbar, wenn das Modul eine neuere Broker-Version bereitstellt. Die Aktion installiert und startet die neuere Version.
- Einstellungen, Zugangsdaten und die gespeicherte MQTT-Datenbank bleiben erhalten. Scheitert der Start des Updates, stellt das Modul den vorherigen Stand wieder her und startet die bisherige Version.

## Datensicherung

Verwende ein vollständiges Symcon-Backup für die Wiederherstellung auf derselben Plattform. Die tägliche Sicherung von `settings.json` enthält die Instanzeinstellungen und die Fehlerhistorie. Das MQTT-Konto mit Passwort-Hash und die persistente MQTT-Datenbank liegen im Ordner `MosquittoBroker/<Instanz-ID>` im Symcon-Datenverzeichnis und werden vom Vollbackup erfasst. Die Datenbank enthält unter anderem Retain-Nachrichten und persistente Sitzungen samt gespeicherten Nachrichten. [Symcon-Dokumentation zur Datensicherung](https://www.symcon.de/de/service/dokumentation/datensicherung/)

Stoppe Mosquitto vor dem Backup über **Stoppen**, damit der Broker seine Datenbank auf den aktuellen Stand schreibt. Erstelle und spiele das Vollbackup nach der Anleitung für dein System ein. Bei aktiviertem Autostart startet der wiederhergestellte Broker mit Symcon. [Backup erstellen](https://www.symcon.de/de/service/dokumentation/datensicherung/backup-erstellen/) · [Backup einspielen](https://www.symcon.de/de/service/dokumentation/datensicherung/backup-einspielen/)

Erstelle das ZIP unter Windows mit erhöhten Administratorrechten. Beim Symcon-Start setzt das Modul den NTFS-Schutz des Broker-Ordners, der Passwort-Hashdatei und der MQTT-Datenbank wieder. Das gilt auch bei ausgeschaltetem Broker-Autostart.

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](../LICENSE).
