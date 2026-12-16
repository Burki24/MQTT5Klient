# MQTT5Klient

[![Symcon](https://img.shields.io/badge/Symcon-PHPModul-brown.svg)](https://www.symcon.de)
[![Modulversion](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FMQTT5Klient%2Frefs%2Fheads%2Fdev%2Flibrary.json&query=%24.version&label=Modulversion&color=blue)](https://github.com/Burki24/MQTT5Klient/blob/dev/library.json)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.0%2B-blue.svg)](library.json)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-brightgreen.svg)](LICENSE)
[![Check Style](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml?query=branch%3Adev)
[![Tests](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml?query=branch%3Adev)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#spenden)

MQTT5Klient verbindet Symcon mit einem vorhandenen lokalen oder entfernten MQTT‑5-Broker. Die Library enthält den Splitter **MQTT 5 Client** und die I/O-Instanz **MQTT 5 Socket**.

Skripte und Module können [empfangene Nachrichten lokal beobachten](Mqtt5Client/README.md#lokale-nachrichtenbeobachtung). Bestehende Verbindungen und Abonnements können Sie unverändert weiterverwenden.

**Hinweis für bestehende Installationen**
Die bisherige Funktion `MOSQ5_GetZigbeeBridgeTopics` ist veraltet und bleibt in der 1.x-Reihe verfügbar. Für das Update müssen Sie weder Instanzen neu anlegen noch Abonnements ändern. Neue Skripte und Module können [bereits beobachtete Nachrichten](Mqtt5Client/README.md#lokale-nachrichtenbeobachtung) je Filter lesen.

## Voraussetzungen

- Symcon ab 9.0
- Ein erreichbarer MQTT‑5-Broker und bei Bedarf seine Zugangsdaten
- Windows x64 oder Linux x64, ARM64 oder ARMv7 für den mitgelieferten Transportprozess

## Installation und Einrichtung

Binde die Library in Symcon ein und lege einen [MQTT 5 Client](Mqtt5Client/README.md) mit einem [MQTT 5 Socket](Mqtt5Socket/README.md) als Gateway an. Trage Host, Port und die gewählte Verbindung über TCP, TLS, WS oder WSS im Socket ein. Die MQTT-Anmeldung und die Abonnements konfigurierst du im Klienten.

Der Klient unterstützt QoS 0 bis 2, persistente MQTT-Sitzungen, Topic Aliases, die erweiterte Anmeldung per SCRAM-SHA-256 und Broker-Umleitungen. Wer einen lokalen Mosquitto installieren oder verwalten möchte, kann das separate Paket **Mosquitto Broker** verwenden.

### Beispiel mit mehreren dingz-Geräten

Wenn deine dingz-Geräte an denselben MQTT-Broker senden, etwa an Mosquitto auf einer Synology, kannst du sie in Symcon über einen gemeinsamen **MQTT 5 Client** mit einem **MQTT 5 Socket** anbinden.

![dingz-Geräte verbinden sich mit Mosquitto. Ein MQTT 5 Socket verbindet den gemeinsamen MQTT 5 Client mit dem Broker. Die einzelnen MQTT Server Geräte nutzen den Client als Gateway.](docs/images/dingz-mqtt-verbindungen.png)

1. Trage im **MQTT 5 Socket** die Adresse und den Port des Brokers ein. Wähle diesen Socket im **MQTT 5 Client** unter **Gateway** aus.
2. Öffne im **MQTT 5 Client** die Liste **Abonnements**, füge eine Zeile hinzu und trage in deren Feld **Topic-Filter** den Wert `dingz/#` ein. Damit empfängt der Client die vom Broker freigegebenen Nachrichten aus dem gesamten dingz-Topic-Zweig. Bei Bedarf kannst du die gewünschten Topic-Filter dort auch einzeln eintragen.
3. Wähle in jeder vorhandenen Instanz **MQTT Server Gerät** unter **Gateway** denselben **MQTT 5 Client** aus. Unter **Thema** steht in jeder Geräteinstanz ihr konkretes Topic, etwa das des Bewegungsmelders mit `/event/pir/0` oder das der Lichtrückmeldung mit `/state/light/0`. Verwende jeweils den vollständigen Pfad mit Geräte-ID und Modell.

Das Broker-Konto des gemeinsamen Klienten braucht Leserechte für die gewünschten Topics und Schreibrechte für die verwendeten Befehlstopics. Prüfe nach dem Umhängen den Nachrichteneingang und die Schaltbefehle der Geräte.

## Umstieg vom bisherigen Paket

Bis Testing 0.58 waren Client und Socket in **Mosquitto Broker** enthalten. **MQTT5Klient verwendet für beide Module neue GUIDs.** Lege deshalb beim Umstieg einen neuen **MQTT 5 Client** und einen neuen **MQTT 5 Socket** an. Eine vorhandene Broker-Instanz kann weiterverwendet werden.

1. Erstelle ein Symcon-Vollbackup. Halte die Einstellungen und Instanz-IDs des bisherigen Klienten und Sockets fest. Prüfe, welche Geräte, Skripte und Ereignisse diese Instanzen oder deren Variablen verwenden.
2. Deaktiviere den bisherigen Klienten und Socket und übernimm die Änderungen. Aktualisiere **Mosquitto Broker** auf die eigenständige Broker-Version (ab Beta 0.59) und installiere anschließend **MQTT5Klient**.
3. Lege einen neuen **MQTT 5 Client** an und verbinde ihn unter **Gateway** mit einem neuen **MQTT 5 Socket**. Übertrage Host, Port und gegebenenfalls TLS- oder WebSocket-Einstellungen in den Socket. Trage die MQTT-Anmeldung, Client-ID, Abonnements und gegebenenfalls den Last Will im Klienten ein. Aktiviere beide Instanzen und prüfe Anmeldung, Empfang und Versand.
4. Verbinde die bisherigen Kindinstanzen mit dem neuen Klienten und ändere die Instanz- und Variablen-IDs in Skripten, Ereignissen und Verknüpfungen. Die Skriptfunktionen behalten ihre Namen. Wenn ein Zusatzmodul kompatible Klienten anhand der Modul-GUID auswählt, braucht es Unterstützung für **MQTT5Klient**. Das betrifft zum Beispiel Z2M-Automations. Prüfe vor dem Wechsel, ob deine Version den neuen Klienten als Gateway anbietet. Lösche alte Instanzen erst nach der Prüfung und nur, wenn du ihre Variablen und Archivdaten nicht mehr benötigst.

Die Änderungen der einzelnen Versionen stehen im [Changelog](CHANGELOG.md).

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](LICENSE). Die Lizenztexte für Go und den WebSocket-Transport liegen im [Laufzeitordner](Mqtt5Socket/runtime).

## Spenden

Mit einer freiwilligen Spende kannst du die Weiterentwicklung dieses Projekts unterstützen.

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://www.paypal.me/BurkhardKneiseler)
