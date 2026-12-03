# Mosquitto Broker

Die Instanz installiert und verwaltet einen lokalen Eclipse-Mosquitto-Broker für MQTT 5 und MQTT 3.1.1. Sie benötigt Symcon ab 9.0 auf Windows x64, Raspberry Pi OS ab Bookworm mit `arm64` oder `armhf` oder SymOS auf einer SymBox mit `arm64`. Symcon 9.1 ist die letzte Symcon-Version für `armhf`. [Symcon-Dokumentation zum Raspberry Pi](https://www.symcon.de/de/service/dokumentation/installation/raspberry-pi/)

## Einrichtung

1. Klicke auf **Mosquitto installieren und starten**. Mit den Voreinstellungen startet der Broker auf `127.0.0.1:1883`.
2. Falls der Port belegt ist, zeigt die Instanz einen verfügbaren Port an. Trage ihn ein, übernimm die Änderung und starte die Installation erneut. Mit **MQTT-Port prüfen** kannst du den eingetragenen Port vorab prüfen.
3. Lege für Geräte im lokalen Netzwerk unter **MQTT-Zugangsdaten festlegen** einen Benutzer an. Aktiviere anschließend **Verbindungen aus dem lokalen Netzwerk zulassen**, übernimm die Änderung und klicke auf **Starten / Konfiguration anwenden**.
4. Unter **Aktive MQTT-Anschlussdaten** findest du die Adresse und den Port, die der laufende Broker verwendet. Gespeicherte Änderungen erscheinen dort nach erfolgreichem Anwenden.

## Vorhandenen Windows-Broker übernehmen

Die Übernahme setzt unter Windows x64 einen regulär installierten **Mosquitto-2.1-Dienst** mit dem Dienstnamen `mosquitto` und dem Standardordner `%ProgramFiles%\mosquitto` voraus. Der Symcon-Dienst benötigt Lesezugriff auf die Quelldateien und Rechte zum Stoppen und Konfigurieren des Windows-Dienstes.

1. Lege eine neue Instanz **Mosquitto Broker** an und öffne **Vorhandenen Windows-Broker übernehmen**.
2. Klicke auf **Windows-Mosquitto-Dienst prüfen**. Die Vorschau zeigt die Version, den MQTT-Port, den LAN-Zugriff und den Autostart der vorhandenen Installation.
3. Trage die erkannten Werte in die Instanz ein und übernimm die Einstellungen. Öffne **Mosquitto übernehmen und starten** und bestätige, dass der bisherige Windows-Dienst dafür gestoppt werden darf.
4. Prüfe die aktiven Anschlussdaten. Geräte und MQTT-Klienten verwenden weiterhin den bisherigen Port und ihre bestehenden Zugangsdaten.

Für die Übernahme unterstützt das Modul Datei-Persistenz mit einem absoluten lokalen Datenpfad und bei Anmeldung das Standard-Passwortdatei-Plugin aus dem Mosquitto-Installationsordner. Die [unterstützten Listener und Bridges](#listener-und-bridges-bei-der-übernahme) erscheinen in der Vorschau.

Das Modul übernimmt die bestehende Laufzeit, die Passwort-Hashdatei und die persistente MQTT-Datenbank in seinen Instanzordner. Es stoppt und deaktiviert dazu den ursprünglichen Windows-Dienst. Dessen Dateien bleiben als Rückfall erhalten. Scheitert die Übernahme, stellt das Modul den vorherigen Dienstzustand wieder her.

Für den übernommenen Broker gelten danach die unten beschriebenen Wartungs- und Sicherungsabläufe. Updates verwenden das geprüfte Paket der Library. Das Symcon-Vollbackup umfasst die übernommenen Daten und die Laufzeit im Instanzordner. Bei aktiviertem Symcon-Autostart startet der wiederhergestellte Broker aus diesem Ordner.

Die Übernahme behält alle Konten samt Passwort-Hashes. Über **MQTT-Zugangsdaten festlegen** kannst du einzelne Konten ergänzen oder ändern.

## Vorhandenen Raspberry-Pi-Broker übernehmen

Unter Raspberry Pi OS übernimmt eine neue **Mosquitto Broker**-Instanz einen regulären `mosquitto.service` aus dem Mosquitto‑2.0-Paket. Die Paketarchitektur muss zur Symcon-Installation passen (`arm64` oder `armhf`). Für die Übernahme muss der Symcon-Dienst als `root` laufen.

1. Öffne **Vorhandenen Raspberry-Pi-Broker übernehmen** und klicke auf **Mosquitto-Dienst auf dem Raspberry Pi prüfen**. Die Vorschau zeigt Version, Port, LAN-Zugriff und Autostart.
2. Speichere die angezeigten Einstellungen in der Symcon-Instanz. Klicke auf **Mosquitto übernehmen und starten** und bestätige das Stoppen des bisherigen Dienstes.
3. Prüfe die aktiven Anschlussdaten. MQTT-Geräte und Anwendungen verwenden danach denselben MQTT-Port und dieselben Zugangsdaten.

Unterstützt werden Datei-Persistenz in `/var/lib/mosquitto` und die Standard-Passwortdatei in `/etc/mosquitto`. Die Paketdatei `mosquitto.conf` kann Einstellungen aus `conf.d` einbinden. Für LAN-Zugriff ist eine Passwortdatei erforderlich. Die [unterstützten Listener und Bridges](#listener-und-bridges-bei-der-übernahme) erscheinen in der Vorschau.

Die Instanz kopiert die vorhandenen Broker-Programme, die Passwort-Hashdatei und die persistente Datenbank. Sie stoppt und maskiert den bisherigen Systemdienst. Seine Dateien bleiben als Rückfall erhalten. Bei einem Fehlschlag stellt das Modul den vorherigen Dienstzustand wieder her.

Ein Symcon-Vollbackup enthält die übernommenen Programme und Daten. Bis zum ersten Update über die Library benötigt der Broker weiterhin die Systembibliotheken des installierten Raspberry-Pi-OS-Pakets. **Mosquitto aktualisieren** wechselt auf die geprüfte Laufzeit der Library. Bei aktiviertem Autostart startet der Broker auch nach dem Einspielen des Vollbackups.

## Vorhandenen SymOS-Broker übernehmen

Unter SymOS unterstützt die Übernahme eine eigenständig eingerichtete, vertrauenswürdige **Mosquitto‑2.1-Laufzeit für ARM64**. Stoppe den bisherigen Broker geordnet, damit er seine MQTT-Datenbank schreibt, und schalte den bisherigen Autostart aus. Die Quelldateien und ihre Laufzeit bleiben als Rückfall erhalten.

Lege die Dateien unter `MosquittoImport/<Ordnername>` im Symcon-Datenverzeichnis ab. `Broker` ist der Standardname. Der Symcon-Dienst muss Eigentümer des Quellordners, der Laufzeit und der Konfigurationsdatei sein. Schreibrechte für andere Konten sind für diese Dateien und Ordner auszuschließen.

```text
MosquittoImport/Broker/
  mosquitto.conf
  credentials
  data/mosquitto.db
  runtime-arm64/
    version
    lib/ld-musl-aarch64.so.1
    usr/bin/mosquitto_passwd
    usr/sbin/mosquitto
    usr/lib/
    usr/share/licenses/mosquitto/
```

Die Datei `version` enthält die genaue Mosquitto-Version, zum Beispiel `2.1.2`. Die Laufzeit enthält ihre vollständigen Bibliotheken und Lizenztexte. Die Konfiguration braucht aktivierte Datei-Persistenz mit `persistence_location data/`. Für die Anmeldung kann sie eine relative Passwortdatei wie `credentials` oder das Standard-Passwortdatei-Plugin aus der Laufzeit verwenden. Die [unterstützten Listener und Bridges](#listener-und-bridges-bei-der-übernahme) erscheinen in der Vorschau.

1. Lege eine neue Instanz **Mosquitto Broker** an, speichere unter **Vorhandenen SymOS-Broker übernehmen** den Quellordner und klicke auf **SymOS-Broker prüfen**.
2. Speichere den erkannten Port und LAN-Zugriff. Lege in Symcon fest, ob der übernommene Broker automatisch starten soll.
3. Wähle **Mosquitto übernehmen und starten** und bestätige, dass der bisherige Broker samt Autostart ausgeschaltet ist.

Anschließend verwaltet die Instanz ihre eigenen Kopien der Programme, der Passwortdatei und der Datenbank. Ein freier Port ist Voraussetzung für den Wechsel. Bei einem Fehlschlag räumt das Modul die unvollständige Kopie auf. **Mosquitto aktualisieren** nutzt anschließend die geprüfte Laufzeit der Library. Das Symcon-Vollbackup enthält die verwaltete Laufzeit, Einstellungen und Daten. Bei aktiviertem Autostart startet der Broker wieder aus dem eingespielten Instanzordner.

### Listener und Bridges bei der Übernahme

Der Broker muss auf demselben System wie Symcon laufen. Die Vorschau zeigt die erkannten IPv4-MQTT-Anschlüsse und Bridge-Ziele. Der erste Anschluss bleibt über die Instanzeinstellungen konfigurierbar. Weitere Anschlüsse übernehmen ihren Port, die Bind-Adresse `127.0.0.1` oder `0.0.0.0` und bei TLS das Serverzertifikat samt unverschlüsseltem PEM-Schlüssel. Die Anmeldung gilt gemeinsam für alle Anschlüsse. Die Übernahme prüft die gesamte Konfiguration vor dem Wechsel. Einstellungen wie WebSockets, eine erzwungene Client-Zertifikatsprüfung am Listener, separate Anmelderegeln je Listener und fremde Plugins meldet sie als nicht unterstützt.

Eine vorhandene Bridge kann ein Ziel mit MQTT 3.1, 3.1.1 oder 5, ihre Client-IDs, Topic-Regeln und Zugangsdaten übernehmen. TLS-Bridges übernehmen eine CA-Datei und bei Bedarf ein Client-Zertifikat mit PEM-Schlüssel. Die Prüfung des Zielzertifikats bleibt aktiv. Bei einer Bridge mit mehreren Zieladressen meldet die Vorschau die Konfiguration als nicht unterstützt.

Unter Windows verwendet die Übernahme absolute lokale TLS-Quelldateien. Auf dem Raspberry Pi liegen sie unter `/etc/mosquitto`, bei SymOS im vorbereiteten Quellordner. Der verwaltete Broker arbeitet mit geschützten Kopien. **Übernommenes TLS, zusätzliche Listener und Bridges verwenden** aktiviert das gespeicherte Profil. Deaktiviere die Option, wenn der Broker mit dem in Symcon eingerichteten Anschluss und den dort angelegten Bridge-Regeln laufen soll.

## Betrieb

- Die Betriebsübersicht zeigt die installierte Mosquitto-Version, die gespeicherte Autostart-Einstellung und die aktiven Anschlussdaten.
- **MQTT-Verbindung testen** verbindet sich vom Symcon-Server aus mit dem aktiven Broker. Gib für einen Test mit Anmeldung Benutzername und Passwort ein. Lasse beide Felder leer, um anonymen Zugriff zu testen. Das Ergebnis unterscheidet einen nicht erreichbaren Port, einen TLS-Fehler und eine abgelehnte MQTT-Anmeldung. Bei TLS vergleicht der Test zuerst das vom Broker vorgelegte Zertifikat mit dem aktiven importierten Zertifikat. Das Modul speichert das Testpasswort nicht.
- **MQTT-Zugangsdaten festlegen** ergänzt ein Benutzerkonto oder ändert das Passwort eines bestehenden Kontos. Der Name darf bis zu 64 Zeichen aus Buchstaben, Ziffern und `_.@-` enthalten und beginnt ohne Bindestrich. Das Passwort besteht aus 12 bis 128 druckbaren ASCII-Zeichen ohne Leerzeichen am Anfang oder Ende. **MQTT-Konto löschen** entfernt das ausgewählte Konto. Solange noch keine Passwortdatei angelegt wurde, erlaubt der Broker lokale Verbindungen ohne Anmeldung. Wird das letzte Konto entfernt, bleibt die Anmeldung Pflicht.
- Mosquitto prüft beim Zustellen gespeicherter Retain-Nachrichten weiterhin die Berechtigung des ursprünglichen Absenders. Zuvor anonym gesendete Retain-Nachrichten können nach Aktivierung der Anmeldung ausbleiben. Der Absender kann sie mit dem neuen Konto erneut veröffentlichen. [Mosquitto-Konfiguration](https://mosquitto.org/man/mosquitto-conf-5.html)
- Mit aktiviertem LAN-Zugriff lauscht der Broker auf allen IPv4-Schnittstellen. Die Erreichbarkeit hängt von der Firewall des Systems ab.
- **Starten / Konfiguration anwenden** startet den Broker oder übernimmt gespeicherte Änderungen durch einen Neustart. Bei unveränderter Konfiguration läuft der Broker weiter.
- **Mosquitto beim Start von Symcon starten** aktiviert den Start beim Hochfahren des Symcon-Dienstes. Die Einstellung ist anfangs aus.
- Auf dem Raspberry Pi und der SymBox sind Ports von 1024 bis 65535 verfügbar. Die Installation benötigt Zugriff auf Docker Hub. Die Instanz lädt die Broker-Dateien von dort und betreibt Mosquitto als eigenen lokalen Prozess.
- **Stoppen** beendet den Broker geordnet. Ein manueller Stopp gilt bis zum nächsten manuellen Start oder bis zum nächsten Dienststart mit aktiviertem Autostart.
- **Status aktualisieren** prüft den aktuellen Prozesszustand. Bei einem Bibliotheksupdate über Module Control wird der Broker geordnet gestoppt. Anschließend kann er wieder gestartet werden.

Läuft auf dem Raspberry Pi oder unter SymOS nach einem Bibliotheksupdate noch ein Broker aus der vorherigen Version, verwende einmal **Stoppen** und anschließend **Starten / Konfiguration anwenden**. So kann Symcon bei einem unerwarteten Dienstende seine Ports auch bei weiterlaufendem Broker erneut öffnen.

### Topic-Rechte für MQTT-Konten

Aktiviere **Topic-Rechte für MQTT-Konten anwenden** und trage Benutzername, Topic-Filter und Berechtigung ein. Du kannst Lesen, Schreiben, Lesen und Schreiben oder Verweigern wählen. Lasse den Benutzernamen für eine Regel für anonyme Clients leer. Ein **globales Muster** gilt für alle Clients. Darin steht `%u` für den MQTT-Benutzernamen und `%c` für die Client-ID. Anonymer Zugriff ist auf den lokalen Broker ohne eingerichtete Anmeldung begrenzt. Wenn die Rechte aktiv sind, brauchen Clients passende Freigaben. Ein passendes Verbot hat Vorrang. Übernimm die Einstellungen und wähle **Starten / Konfiguration anwenden**. [Mosquitto-Konfiguration](https://mosquitto.org/man/mosquitto-conf-5.html)

#### Vorhandene ACL-Datei importieren

1. Öffne in der Broker-Instanz **MQTT-Topic-Rechte** und wähle **ACL-Datei importieren**. Gib den absoluten Dateipfad auf dem Symcon-System ein. Unterstützt werden Mosquitto-ACL-Dateien im UTF‑8-Format mit `user`-, `topic`- und `pattern`-Einträgen bis 256 KiB.
2. Der Import ersetzt die gespeicherten Topic-Regeln und aktiviert die Liste. Prüfe die Regeln in der Konsole und klicke auf **Starten / Konfiguration anwenden**, damit der laufende Broker sie verwendet. Bei einer fehlerhaften Regel zeigt die Konsole die Zeilennummer. Die gespeicherten Regeln bleiben in diesem Fall erhalten.
3. Die importierten Regeln und die erzeugte ACL-Datei sind Teil des Symcon-Vollbackups. Die Quelldatei kannst du danach unabhängig von Symcon verwalten.

Bei der [Übernahme eines vorhandenen lokalen Brokers](#listener-und-bridges-bei-der-übernahme) liest Symcon eine für den gesamten Broker konfigurierte `acl_file` mit ein. Die Vorschau zeigt die Anzahl der Regeln. Auf dem Raspberry Pi muss die Datei unter `/etc/mosquitto` liegen, unter SymOS im vorbereiteten Quellordner. Windows unterstützt absolute lokale Pfade und Pfade relativ zum Mosquitto-Installationsordner.

Die übernommene ACL gilt ab dem ersten Start. Über **Übernommene ACL bearbeiten** kopierst du die Regeln in die editierbare Liste. Eine aktivierte editierbare Liste hat Vorrang. Schalte **Übernommene ACL verwenden** aus, wenn die übernommene ACL bei deaktivierter Liste ebenfalls entfallen soll.

## TLS am MQTT-Port

1. Lege das Serverzertifikat samt benötigter Zertifikatskette und den passenden unverschlüsselten privaten Schlüssel als PEM-Dateien auf dem Symcon-Host ab. Wähle **TLS für eingehende MQTT-Verbindungen** und **Broker-TLS-Dateien importieren**. Gib beide absoluten Pfade an.
2. Aktiviere **TLS am MQTT-Port verwenden**, übernimm die Einstellungen und wähle **Starten / Konfiguration anwenden**. Der konfigurierte Port erwartet danach TLS. Verwende bei Clients einen Hostnamen oder eine IP-Adresse aus dem Zertifikat und hinterlege bei Bedarf die zugehörige CA.
3. Prüfe die Verbindung über **MQTT-Verbindung testen**. Der Test verwendet den tatsächlich aktiven Anschluss. Benutzername und Passwort richtest du über **MQTT-Zugangsdaten festlegen** ein.

Zum Erneuern importierst du das neue Zertifikat und den Schlüssel und wendest sie über **Starten / Konfiguration anwenden** an. Scheitert der Start beim Wechsel an einem laufenden Broker, startet die bisherige Konfiguration mit ihrem Zertifikat. Der neue Import bleibt für die Korrektur gespeichert.

## Wartung

- **Fehlerhistorie** zeigt bis zu zehn Betriebsfehler mit Zeit, Aktion und Meldung. Aufeinanderfolgende identische Meldungen erscheinen einmal. Die Historie wird in der Symcon-Instanz gespeichert.
- **Mosquitto reparieren** ersetzt beschädigte oder fehlende Programmdateien einer vorhandenen Installation durch das geprüfte Paket des Moduls.
- **Mosquitto aktualisieren** ist verfügbar, wenn das Modul eine neuere Broker-Version bereitstellt. Die Aktion installiert und startet die neuere Version.
- Einstellungen, Zugangsdaten und die gespeicherte MQTT-Datenbank bleiben erhalten. Scheitert der Start des Updates, stellt das Modul den vorherigen Stand wieder her und startet die bisherige Version.

## Zwei Broker per MQTT 5 verbinden

1. Lege zwei Instanzen **Mosquitto Broker** an und starte sie auf unterschiedlichen Ports, zum Beispiel 1883 und 1884. Für zwei Broker auf demselben Symcon-System genügt der lokale Zugriff.
2. Öffne auf Broker A **MQTT‑5-Bridges**. Füge eine Regel hinzu, zum Beispiel mit dem Namen `BrokerB`, Zielhost `127.0.0.1`, Zielport `1884`, Topic-Filter `z2ma/mesh/#`, Richtung **Beide Richtungen** und QoS 1. Übernimm die Instanzeinstellungen.
3. Erfordert Broker B eine Anmeldung, hinterlege dessen Benutzernamen und Passwort auf Broker A über **Bridge-Zugangsdaten setzen** für `BrokerB`. Beide Felder leer lassen, um gespeicherte Zugangsdaten zu entfernen. Hinterlege sie bei einem Wechsel des Zielhosts oder Zielports erneut.
4. Klicke auf Broker A auf **Starten / Konfiguration anwenden**. Mosquitto verbindet sich automatisch mit Broker B und stellt nach einem Ausfall die Verbindung wieder her.

Für einen bidirektionalen Streckensatz genügt die Konfiguration auf Broker A. Weitere Filter für dasselbe Ziel erhalten denselben Bridge-Namen. Für zusätzliche Ziele verwende eigene Namen. Die Richtungen beziehen sich auf den Broker, auf dem du die Regel speicherst. Optionale lokale und entfernte Präfixe übersetzen die Topic-Pfade. Bei `sensor/#`, lokalem Präfix `a/` und entferntem Präfix `b/` wird beispielsweise `a/sensor/temperatur` zu `b/sensor/temperatur`. Bei zwei Instanzen auf demselben System bleibt der Verkehr mit `127.0.0.1` auf diesem System.

Für eine verschlüsselte Bridge speicherst du zuerst die Regel mit dem TLS-Port des Zielbrokers. Dann importierst du unter **Bridge-TLS einrichten** das PEM-Zertifikat der vertrauenswürdigen CA oder ein CA-Bundle für diesen Bridge-Namen. Fordert das Ziel ein Client-Zertifikat, importiere dazu dessen PEM-Zertifikat und den passenden unverschlüsselten PEM-Schlüssel. Wende die Konfiguration an. Mosquitto prüft das Zielzertifikat und den Zielhost. Verwende `127.0.0.1` als TLS-Ziel, wenn diese IP-Adresse im Zertifikat eingetragen ist.

Die TLS-Dateien sind an den Bridge-Namen und das gespeicherte Ziel gebunden. Importiere sie erneut, wenn sich Host oder Port ändern. Über **TLS für die Bridge entfernen** kannst du die Bridge wieder für einen unverschlüsselten Zielanschluss konfigurieren. [Mosquitto-Bridge-Konfiguration](https://mosquitto.org/man/mosquitto-conf-5.html)

### Betriebsstatus der Bridges

Unter **Betriebsstatus der angewendeten Bridges** steht je Bridge eine Zeile mit Ziel, Verbindungszustand, letzter Zustandsänderung und letztem bekannten Fehler. Mehrere Topic-Regeln mit demselben Bridge-Namen teilen sich diese Zeile. Der letzte Fehler bleibt nach einer erfolgreichen Wiederverbindung als Diagnosehinweis sichtbar.

Die Anzeige wird im Betrieb alle 30 Sekunden und über **Status aktualisieren** aktualisiert. Bei einer bestehenden Bridge übernimmst du die Diagnose mit **Starten / Konfiguration anwenden**. Die Meldungen unterscheiden unter anderem eine abgelehnte MQTT-Anmeldung, einen TLS-Fehler und eine unterbrochene Verbindung.

## Datensicherung

Verwende ein vollständiges Symcon-Backup für die Wiederherstellung auf derselben Plattform. Die tägliche Sicherung von `settings.json` enthält die Instanzeinstellungen und die Fehlerhistorie. Der Ordner `MosquittoBroker/<Instanz-ID>` enthält die Passwort-Hashes aller Konten, die aktiven Topic-Rechte, die Datenbank und das übernommene Broker-Profil. Der Ordner gehört zum Vollbackup. In der Datenbank liegen unter anderem Retain-Nachrichten und persistente Sitzungen samt gespeicherten Nachrichten. [Symcon-Dokumentation zur Datensicherung](https://www.symcon.de/de/service/dokumentation/datensicherung/)

Stoppe Mosquitto vor dem Backup über **Stoppen**, damit der Broker seine Datenbank auf den aktuellen Stand schreibt. Erstelle und spiele das Vollbackup nach der Anleitung für dein System ein. Bei aktiviertem Autostart startet der wiederhergestellte Broker mit Symcon. [Backup erstellen](https://www.symcon.de/de/service/dokumentation/datensicherung/backup-erstellen/) · [Backup einspielen](https://www.symcon.de/de/service/dokumentation/datensicherung/backup-einspielen/)

Die integrierte Dateipersistenz von Mosquitto 2.1.4 speichert MQTT‑5-Sitzungen mit `Clean Start = 1` auch bei einer Sitzungsdauer größer null nicht in der Datenbank. Beim Broker-Neustart fehlen diese Sitzungen und ihre wartenden Nachrichten. Prüfe bei Anwendungen, die auf diese Daten angewiesen sind, ob der Klient `Clean Start = 0` mit einer eindeutigen Client-ID und positiver Sitzungsdauer verwenden kann. Damit kann er beim ersten Verbinden eine Sitzung anlegen und sie beim erneuten Verbinden fortsetzen. [Mosquitto-Issue #3759](https://github.com/eclipse-mosquitto/mosquitto/issues/3759)

Die importierten Zertifikate, CA-Dateien und privaten Schlüssel liegen als geschützte Kopien im Instanzordner. Das Vollbackup enthält sie zusammen mit den TLS-Einstellungen. Nach dem Restore verwendet der Broker diese Kopien unabhängig von den ursprünglichen Importpfaden. Das Vollbackup enthält private Schlüssel und ist entsprechend vertraulich zu behandeln.

Erstelle das ZIP unter Windows mit erhöhten Administratorrechten. Beim Symcon-Start setzt das Modul den NTFS-Schutz des Broker-Ordners, der Passwort-Hashdatei, der Konfigurationsdatei, der MQTT-Datenbank und der TLS-Dateien wieder. Das gilt auch bei ausgeschaltetem Broker-Autostart.

Mosquitto benötigt das Passwort eines Bridge-Ziels für die Anmeldung im Original. Es steht im zugehörigen Symcon-Attribut oder im geschützten Übernahmeprofil sowie in der aktiven Broker-Konfiguration. Diese Dateien und Einstellungen gehören zum Vollbackup. Behandle das Backup entsprechend vertraulich.

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](../LICENSE).
