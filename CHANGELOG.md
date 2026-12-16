# Unveröffentlicht

## Neu

- Mit `MOSQ5_GetTopicObserverSnapshot` können Anwendungen bereits lokal beobachtete Meldungen zu ihrem Filter abfragen. Die ältere Funktion `MOSQ5_GetZigbeeBridgeTopics` ist veraltet und bleibt für vorhandene Skripte und Module in 1.x verfügbar. Instanzen und Abonnements können bestehen bleiben.
- Skripte und Module können die letzte eingegangene Nachricht pro Topic lokal abfragen. Die Beobachtung nutzt vorhandene Abonnements und funktioniert auch mit Binärdaten. Bestehende Instanzen bleiben verbunden und behalten ihre Einstellungen.

- Unter **Spenden / Schenkung** öffnet das PayPal-Logo in jeder Instanzkonfiguration die PayPal.Me-Seite des Autors.

## Fixes

- Der **MQTT 5 Client** verarbeitet gebündelte QoS‑0-Nachrichten mit weniger Aufwand für den Sitzungszustand. Angeschlossene Geräte erhalten die Nachrichten weiterhin einzeln und in der ursprünglichen Reihenfolge.
- Wenn eine Empfangsrunde ihr Zeitbudget ausschöpft, prüft der **MQTT 5 Socket** den Puffer früher erneut. Dadurch können wartende Nachrichten schneller an die Geräte weitergegeben werden.
- Der **MQTT 5 Client** verwendet denselben JSON-Inhalt für Debug, **Letzte Nachricht** und den MQTT‑5-Datenfluss. Binäre Nutzdaten werden für beide Geräteformate gemeinsam in Hex umgewandelt.

# 05.12.2026 - Version 1.10 (Beta)

## Neu

- Im **MQTT 5 Client** lässt sich **Letzte Nachricht** unter **Abonnements** abschalten oder per Topic-Filter eingrenzen. Die Aktualisierung bleibt standardmäßig aktiv. Beim Abschalten bleibt der letzte Wert erhalten. Angeschlossene Geräte erhalten weiterhin alle Nachrichten aus ihren Abonnements.
- Die [Anleitung für dingz](README.md#beispiel-mit-mehreren-dingz-geräten) zeigt, wie mehrere Geräteinstanzen einen gemeinsamen Klienten und Socket nutzen.
- Das [PHP-Skript zur Lastanalyse](docs/MQTT5-Lastanalyse.php) erfasst über fünf Minuten die Skriptbelegung in Symcon und zeigt die Hauptverursacher.

## Fixes

- Der **MQTT 5 Client** erzeugt das JSON für den Debug und **Letzte Nachricht** nur einmal pro empfangener Nachricht.
- **MQTT 5 Socket** benötigt bei mehreren Verbindungen weniger PHP-Skriptaufrufe. Bei hohem Nachrichtenaufkommen oder einem Keepalive von einer Sekunde fragt er den Transportprozess weiterhin im kurzen Takt ab.
- Bei mehreren aufeinanderfolgenden QoS‑0-Nachrichten kann der **MQTT 5 Socket** sie gemeinsam vom Transportprozess abholen und gesammelt an den Klienten übergeben. Geräteinstanzen erhalten jede Nachricht einzeln in der ursprünglichen Reihenfolge.

# 03.12.2026 - Version 1.0

## Neu

- **Version 1.0** ist die erste Stable-Ausgabe von **MQTT5Klient**. Wer bereits die eigenständige Beta verwendet, kann die vorhandenen Client- und Socket-Instanzen weiterverwenden. [Umstieg vom früheren kombinierten Paket](README.md#umstieg-vom-bisherigen-paket)

# 03.12.2026 - Version 0.62 (Beta)

## Neu

- **MQTT5Klient** ist als eigenständige Bibliothek mit **MQTT 5 Client** und **MQTT 5 Socket** verfügbar. Sie übernimmt den Klientenstand aus Testing 0.58 von Mosquitto Broker.
- Client und Socket erhalten eigene Modul-GUIDs für die eigenständige Store-Library. **Achtung beim Umstieg.** Wer vom kombinierten Paket wechselt, muss beide Instanzen neu anlegen. [Anleitung zum Paketwechsel](README.md#umstieg-vom-bisherigen-paket)

## Fixes

- Beim normalen Deaktivieren unter Windows erreicht das MQTT-DISCONNECT den Broker auch bei verzögertem Lesen. Der Broker veröffentlicht dabei keinen Last Will.

Die vorherige Entwicklung steht in der [Änderungshistorie der kombinierten Bibliothek](https://github.com/Burki24/Symcon_Mosqitto/blob/48d9819cd83f6d84101258094ac720b67548fd2e/CHANGELOG.md).
