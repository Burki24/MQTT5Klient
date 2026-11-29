# Portablen Mosquitto-Broker unter SymOS übernehmen

## Kontext

Die SymBox verwendet SymOS. Das Modul kann eine portable Mosquitto-Laufzeit auf ARM64 verwalten. Für die Übernahme stehen die bisherige Broker-Konfiguration, die Passwortdatei und die persistente Datenbank zur Verfügung.

## Entscheidung

- Die unterstützte Quelle liegt unter `MosquittoImport` im Symcon-Datenverzeichnis. Die Vorschau prüft Dateipfade, Eigentümer, Rechte, ARM64-Programmdateien und die unterstützte Broker-Konfiguration. Der Anwender stoppt den bisherigen Broker geordnet und schaltet dessen Autostart aus.
- Nach der Bestätigung prüft die Instanz, ob der ursprüngliche Port frei ist und die Dateien noch dem geprüften Stand entsprechen. Sie kopiert die Programme, Bibliotheken, Passwortdatei und Datenbank und startet ihre eigene Kopie. Die Quelldateien liegen weiterhin im bisherigen Ordner.
- Die Instanz stellt das kopierte Programm und seine Bibliotheken vollständig im eigenen Laufzeitordner bereit. Interne Bibliothekslinks werden in reguläre Dateien aufgelöst. Die bestehende Wartung verwendet danach das geprüfte Paket der Library. Vollbackup und Autostart folgen dem bestehenden Linux-Ablauf.
- Ein Fehler oder eine unterbrochene Übernahme räumt die verwaltete Kopie auf. Der Übergang benötigt keine Änderungen an den SymOS-Startskripten.

## Prüfung

Übernahme, Fehlerfälle, Update und Vollbackup-Restore wurden mit Symcon 9.0 in einer ARM64-VM über die SymBox-Plattformauswahl geprüft. [Testnachweis](../../PROJECT_CONTEXT.md#übernahme-einer-portablen-symos-installation)

Die Übernahme auf physischer SymBox-Hardware und der Sicherungsablauf über die SymOS-Weboberfläche bleiben offen.
