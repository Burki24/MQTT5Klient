# MQTT 5 Socket

Der **MQTT 5 Socket** ist die I/O-Instanz für einen [MQTT 5 Client](../Mqtt5Client/README.md) ab Symcon 9.0. Er öffnet die TCP- oder TLS-Verbindung zum Broker und stellt sie nach einer Unterbrechung automatisch wieder her.

Die Bibliothek bringt den Transportprozess für Windows x64 und für Linux x64, ARM64 und ARMv7 mit. Symcon startet ihn automatisch und verarbeitet MQTT-Nachrichten in kurzen Timeraufrufen. Beim Neuverbinden gelten die zuletzt angewendeten Einstellungen.

## Einrichtung

1. Wähle im **MQTT 5 Client** einen **MQTT 5 Socket** als Gateway. Verwende pro Klient eine eigene Socket-Instanz.
2. Trage die Adresse und den Port des Brokers ein. Für einen Broker auf demselben Rechner sind `127.0.0.1` und `1883` üblich.
3. Aktiviere TLS, wenn der Broker TLS verwendet. Lass die Zertifikats- und Hostnamenprüfung aktiv. Für eine eigene Zertifizierungsstelle oder ein Klient-Zertifikat kannst du absolute Pfade zu lokal lesbaren PEM-Dateien eintragen. Das TLS-Schlüsselpasswort gehört in den Socket. MQTT-Benutzername und Passwort gehören in den Klienten.
4. Aktiviere den Socket und übernimm die Änderungen. Die Instanz zeigt bei bestehender TCP- oder TLS-Verbindung den Status **Aktiv**. Den Status der MQTT-Anmeldung und Abonnements zeigt der verbundene **MQTT 5 Client**.

Dateien für TLS werden im Vollbackup erfasst, wenn sie im Symcon-Datenordner liegen.

Die Instanzkonfiguration zeigt fehlende Transportvoraussetzungen direkt im Status an. Sobald die gemeldete Voraussetzung erfüllt ist, übernimm die Einstellungen erneut. Bei einem vorübergehenden Verbindungsfehler versucht der Socket die Verbindung automatisch wiederherzustellen.

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](../LICENSE).
Für die eingebundene Go-Standardbibliothek gelten die [Go-Lizenz](runtime/GO-LICENSE) und die [Patentfreigabe](runtime/GO-PATENTS).
