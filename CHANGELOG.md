# Unveröffentlicht

## Neu

- **MQTT 5 Client** unterstützt pro Abonnement Abo-Kennungen, Retain As Published und die Auswahl, wann der Broker gespeicherte Nachrichten zustellt. Die Optionen stehen in der Konsole und über `MOSQ5_SubscribeWithOptions` zur Verfügung.
- **MQTT 5 Client** ergänzt den Last Will um Datenformat, Nachrichtenablauf, Inhaltstyp, Antwort-Topic, Korrelationsdaten und Benutzereigenschaften.
- **MQTT 5 Client** unterstützt Topic Aliases in Empfangs- und Senderichtung. Symcon erhält weiterhin den vollständigen Topic-Namen. Jede neue Verbindung handelt ihre Grenzen und Zuordnungen neu aus.
- **MQTT 5 Client** unterstützt die erweiterte Anmeldung mit SCRAM-SHA-256. Die erneute Authentifizierung auf der laufenden Verbindung lässt sich in der Konsole oder per Skript anstoßen.
- **MQTT 5 Client** und **MQTT 5 Socket** unterstützen vorübergehende und dauerhafte Broker-Umleitungen über MQTT‑5 Server Reference. Die Option wird im Socket eingeschaltet.
- **MQTT 5 Socket** kann Broker über WebSocket (WS) oder verschlüsseltes WebSocket (WSS) erreichen. Der WebSocket-Pfad wird in der Socket-Instanz eingestellt.

## Fixes

- **MQTT 5 Client** und **MQTT 5 Socket** senden PINGREQ bei einer Broker-Vorgabe von einer Sekunde mit Zeitreserve vor Ablauf des Keepalive-Intervalls. Der Sendetakt bleibt auch bei verspäteten Broker-Antworten erhalten.
- **MQTT 5 Client** hält das vom Broker ausgehandelte Paketlimit auch bei Bestätigungen, Keepalive und Sitzungsfortsetzung ein. Wenn ein erforderliches Steuerpaket zu groß ist, meldet der Klient den Grund und schließt die Verbindung.
- **MQTT 5 Client** übernimmt die vom Broker angekündigte Sitzungsdauer auch bei einer lokal eingestellten Dauer von `0`. Bei der Wiederverbindung setzt er ausstehende QoS‑2-Freigaben in der Reihenfolge fort, in der der Broker die zugehörigen Nachrichten bestätigt hat.
- **MQTT 5 Client** überspringt Platzhalter und gemeinsame Abonnements, wenn der Broker sie nicht unterstützt. Die betroffenen Filter bleiben im Abonnement-Ergebnis nachvollziehbar.
- **MQTT 5 Client** weist ungültige Broker-Pakete und Bestätigungen zurück. Der Socket sendet den MQTT-Fehlergrund, wenn das Broker-Limit und die Verbindung es zulassen, und verbindet sich anschließend erneut.
- **MQTT 5 Client** begrenzt eingehende QoS‑1- und QoS‑2-Veröffentlichungen gemeinsam. Beim Wiederverbinden startet das Empfangsfenster leer. Offene QoS‑2-Vorgänge der fortgesetzten Sitzung können weiterhin abgeschlossen werden.

# 02.12.2026 - Version 0.39 (Beta)

## Neu

- **Mosquitto Broker** importiert vorhandene `acl_file`-Regeln in die editierbare Topic-Liste und übernimmt die brokerweite ACL beim Wechsel eines lokalen Brokers zu Symcon. Der Import unterstützt benutzerbezogene Regeln, anonyme Regeln und globale Muster.
- **MQTT 5 Client** unterstützt einen konfigurierbaren Last Will mit Topic, Inhalt, QoS, Retain und Will-Verzögerung.
- **MQTT 5 Socket** trennt eine laufende MQTT-Sitzung beim Deaktivieren des Sockets und beim regulären Herunterfahren von Symcon geordnet. Die Last-Will-Nachricht bleibt dabei aus.
- **MQTT 5 Client** kann einzelne Filter aus Skripten an- und abmelden, MQTT-Bestätigungen abfragen und die Änderungen beim Wiederverbinden anwenden.
- **Mosquitto Broker** verwaltet mehrere Konten mit optionalen Lese- und Schreibrechten pro Topic-Filter. Beim Ändern eines Kontos bleiben die übrigen Passwort-Hashes erhalten.
- **Mosquitto Broker** übernimmt unterstützte TLS-Anschlüsse, weitere MQTT-Listener und vorhandene Bridges eines lokalen Brokers unter Windows, auf dem Raspberry Pi und unter SymOS. Die Vorschau zeigt Anschlüsse und Bridge-Ziele.
- **Mosquitto Broker** zeigt für jede angewendete Bridge Ziel, Verbindungszustand, letzte Zustandsänderung und den letzten bekannten Betriebsfehler an.
- **Mosquitto Broker** unterstützt TLS am MQTT-Port und für ausgehende MQTT‑5-Bridges. Die Konsole importiert PEM-Dateien, prüft den aktiven TLS-Port und sichert das importierte Material im Symcon-Vollbackup.
- **MQTT 5 Client** stellt die ausgehandelten Broker-Grenzen für QoS, Paketgröße, Empfangsfenster und gespeicherte Nachrichten über `MOSQ5_GetBrokerCapabilities` bereit.
- **MQTT 5 Client** stellt über `MOSQ5_GetZigbeeBridgeTopics` die Basistopics bereit, die der Client in seiner aktuellen Sitzung als online empfangen hat.

- **MQTT 5 Client** zeigt per PHP den Status einer einzelnen QoS-1- oder QoS-2-Sendung an. Skripte können zwischen ausstehend, bestätigt, abgelehnt, abgebrochen, abgelaufen und unbekannt unterscheiden.
- **MQTT 5 Client** kann MQTT‑5-Sitzungen nach einer Verbindungsunterbrechung fortsetzen. Wenn der Broker die Sitzung vorhält, bleiben Abonnements und offene QoS-Sendungen erhalten. Die Sitzungsdauer ist in der Instanz einstellbar und steht standardmäßig bei 0.

## Fixes

- **Mosquitto Broker** erkennt laufende Windows-Broker auch dann, wenn Windows den Programmpfad als 8.3-Kurzpfad meldet. Das behebt Probleme beim Anwenden einer Bridge-Konfiguration und beim Stoppen des Brokers.

# 02.12.2026 - Version 0.28 (Beta)

## Neu

- **MQTT 5 Client** macht Broker-Bestätigungen für einzelne QoS-1- und QoS-2-Sendungen per PHP abrufbar. Parallele Veröffentlichungen und nach einer Wiederverbindung erneut vergebene Paket-IDs bleiben unterscheidbar.

## Fixes

- **MQTT 5 Socket** zeigt fehlende Transportvoraussetzungen direkt in der Instanzkonfiguration an. Der Socket prüft die Plattform, die Transportdatei und die benötigten PHP-Funktionen vor dem Start.
- TLS-Klientenschlüssel lassen sich auch verwenden, wenn Symcon auf dem System keine Standardkonfiguration für OpenSSL vorfindet.

# 01.12.2026 - Version 0.23 (Beta)

## Fixes

- Die Windows-Tests für Portprüfung, Installation und Start verwenden eigene Testports. Bei einem Fehler zeigen sie den betroffenen Port, die Modulmeldung und den fehlgeschlagenen Schritt an.

# 01.12.2026 - Version 0.22 (Beta)

## Neu

- **MQTT 5 Client** zeigt Zeitpunkt und Grund der letzten Unterbrechung auch nach der Wiederverbindung an.

## Fixes

- **MQTT 5 Socket** hält die Broker-Verbindung in einem lokalen Transportprozess und gibt den Symcon-Skriptthread zwischen den Timeraufrufen frei. Der Wiederaufbau abonniert die MQTT-Themen erneut und verwendet die zuletzt angewendeten Einstellungen.

# 01.12.2026 - Version 0.21 (Beta)

## Neu

- **MQTT 5 Socket** übernimmt TCP, TLS und den Wiederaufbau der Verbindung als eigene I/O-Instanz. **Achtung** Bestehende MQTT‑5-Klienten benötigen den Socket als Gateway. Skripte und eigene Kindmodule lesen empfangenen Text aus `Payload` und Binärdaten aus `PayloadHex`.
- Broker, Socket und Klient liefern Debug-Meldungen in der Verwaltungskonsole. Der Klient zeigt Verbindungsaufbau, Wiederverbindung, Abonnements und Fehler sowie vollständige MQTT-Topics, Nutzdaten und Eigenschaften an. Zugangsdaten bleiben geschützt.

## Fixes

- Der MQTT‑5-Klient empfängt große, fragmentierte Nachrichten vollständig. Symcon kürzt dabei keine noch unvollständigen Pakete mehr, die zuvor zu wiederholten Verbindungsabbrüchen führen konnten.

# 01.12.2026 - Version 0.19 (Beta)

## Neu

- Unter SymOS übernimmt eine neue Broker-Instanz einen vorbereiteten portablen Mosquitto‑2.1-Broker für ARM64. Laufzeit, Passwortdatei und MQTT-Daten bleiben beim Wechsel, bei Updates und im Symcon-Vollbackup verfügbar.
- Auf Raspberry Pi OS übernimmt eine neue Broker-Instanz einen vorhandenen Mosquitto‑2.0-Systemdienst mit seiner Laufzeit, Passwortdatei und MQTT-Datenbank. Der übernommene Broker lässt sich über die Library aktualisieren und per Symcon-Vollbackup sichern und wiederherstellen.
- Eine neue Broker-Instanz kann den vorhandenen Mosquitto‑2.1-Dienst unter Windows x64 übernehmen. Laufzeit, Zugangsdaten und MQTT-Daten werden in den Instanzordner kopiert und sind anschließend in Updates und Symcon-Vollbackups eingeschlossen.
- Zwei Mosquitto-Instanzen können ausgewählte Topics über eine native MQTT‑5-Bridge in einer oder beiden Richtungen austauschen. Topic-Präfixe und Zugangsdaten lassen sich je Ziel konfigurieren.
- Die Instanz **MQTT 5 Client** sendet und empfängt MQTT‑5-Nachrichten mit QoS 0, 1 oder 2, Retain und MQTT‑5-Eigenschaften direkt in Symcon.
- Die Instanz zeigt die letzten zehn Betriebsfehler mit Zeit, Aktion und Meldung in einer Fehlerhistorie.
- Die Konsole kann Mosquitto reparieren und auf eine neuere geprüfte Version aktualisieren. Bei einem fehlgeschlagenen Start stellt das Modul die bisherige Broker-Version und MQTT-Datenbank wieder her.
- Die Betriebsübersicht zeigt die Mosquitto-Version und den gespeicherten Autostart. Der MQTT-Verbindungstest unterscheidet einen nicht erreichbaren Port von einer abgelehnten Anmeldung.
- Die Instanz **Mosquitto Broker** installiert unter Windows x64 einen lokalen MQTT-Broker und verwaltet Port, Netzwerkzugriff, Zugangsdaten, Start, Stopp und Autostart direkt aus der Symcon-Konsole.
- Dieselbe Instanz kann Mosquitto auch auf Raspberry Pi OS mit `arm64` oder `armhf` installieren, konfigurieren und beim Start des Symcon-Dienstes automatisch starten.
- Auf einer SymBox mit `arm64` lässt sich Mosquitto ebenfalls direkt aus der Symcon-Konsole installieren, konfigurieren, starten und stoppen. Autostart ist über die Instanz einstellbar.
- Die Konsole installiert und startet Mosquitto mit einer Aktion, schlägt bei einem nicht verfügbaren MQTT-Port eine Alternative vor und zeigt die tatsächlich aktiven Anschlussdaten an.
- Der Modulquellcode steht unter der PolyForm Noncommercial License 1.0.0.

## Fixes

- Auf Raspberry Pi und SymOS kann Symcon seine Ports nach einem unerwarteten Dienstende erneut öffnen, auch wenn der mit dieser Version gestartete Mosquitto-Broker weiterläuft.
- Der MQTT‑5-Klient verbindet sich nach einem Abbruch über seinen eigenen TCP/TLS-Transport und abonniert seine Topics erneut. **Achtung** Bei bestehenden Instanzen müssen Host, Port und TLS-Optionen einmalig aus dem bisherigen Client Socket übertragen werden.
- Der MQTT‑5-Klient zeigt Fehler beim Senden und beim Verarbeiten von Broker-Paketen auf Deutsch an.
- Unter Windows kann ein erhöhtes Administratorkonto das Vollbackup mit MQTT-Zugangsdaten und Datenbank erstellen. Beim Symcon-Start stellt das Modul den NTFS-Schutz der wiederhergestellten Dateien wieder her.
- Portprüfung, Installation mit Start, Speichern von MQTT-Zugangsdaten und der MQTT-Verbindungstest lassen sich unter Symcon 9.0 über das Formular ausführen.
- Unter Linux korrigiert Mosquitto beim Start die Dateirechte für Zugangsdaten und MQTT-Daten nach dem Einspielen eines Symcon-Vollbackups.
