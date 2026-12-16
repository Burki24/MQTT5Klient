# MQTT 5 Socket

[![Symcon](https://img.shields.io/badge/Symcon-PHPModul-brown.svg)](https://www.symcon.de)
[![Modulversion](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FBurki24%2FMQTT5Klient%2Frefs%2Fheads%2Fdev%2Flibrary.json&query=%24.version&label=Modulversion&color=blue)](https://github.com/Burki24/MQTT5Klient/blob/dev/library.json)
[![Symcon Version](https://img.shields.io/badge/Symcon%20Version-9.0%2B-blue.svg)](../library.json)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-brightgreen.svg)](../LICENSE)
[![Check Style](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml?query=branch%3Adev)
[![Tests](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml?query=branch%3Adev)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#spenden)

Der **MQTT 5 Socket** ist die I/O-Instanz für einen [MQTT 5 Client](../Mqtt5Client/README.md) ab Symcon 9.0. Er verbindet sich über TCP, TLS, WS oder WSS mit dem Broker und stellt die Verbindung nach einer Unterbrechung automatisch wieder her.

Die Bibliothek bringt den Transportprozess für Windows x64 und für Linux x64, ARM64 und ARMv7 mit. Symcon startet ihn automatisch. Bei wenig Verkehr fragt der Socket den Transportprozess alle 500 ms ab, bei hohem Nachrichtenaufkommen alle 200 ms. Beim Neuverbinden gelten die zuletzt angewendeten Einstellungen.

Der Socket kann bis zu acht aufeinanderfolgende QoS‑0-Nachrichten gemeinsam vom Transportprozess abholen und gesammelt an den Klienten übergeben. Geräteinstanzen erhalten jede Nachricht einzeln in der ursprünglichen Reihenfolge.

Bei einem Keepalive von einer Sekunde bleibt der Transporttakt bei 200 ms. Bei verzögerten Broker-Antworten sendet der Klient weiterhin im vereinbarten Intervall. Bleibt eine Antwort zehn Sekunden aus, schließt er die Verbindung.

## Einrichtung

Beim Umstieg vom kombinierten Paket **Mosquitto Broker** lege einen neuen Socket und einen neuen Klienten an. [Anleitung zum Paketwechsel](../README.md#umstieg-vom-bisherigen-paket)

1. Wähle im **MQTT 5 Client** einen **MQTT 5 Socket** als Gateway. Verwende pro Klient eine eigene Socket-Instanz.
2. Trage die Adresse und den Port des Brokers ein. Für einen Broker auf demselben Rechner sind `127.0.0.1` und `1883` üblich.
3. Aktiviere TLS, wenn der Broker TLS verwendet. Lass die Zertifikats- und Hostnamenprüfung aktiv. Für eine eigene Zertifizierungsstelle oder ein Klient-Zertifikat kannst du absolute Pfade zu lokal lesbaren PEM-Dateien eintragen. Das TLS-Schlüsselpasswort gehört in den Socket. MQTT-Benutzername und Passwort gehören in den Klienten.
4. Aktiviere den Socket und übernimm die Änderungen. Die Instanz zeigt bei bestehender Transportverbindung den Status **Aktiv**. Den Status der MQTT-Anmeldung und Abonnements zeigt der verbundene **MQTT 5 Client**.

Dateien für TLS werden im Vollbackup erfasst, wenn sie im Symcon-Datenordner liegen.

Die Instanzkonfiguration zeigt fehlende Transportvoraussetzungen direkt im Status an. Sobald die gemeldete Voraussetzung erfüllt ist, übernimm die Einstellungen erneut. Bei einem vorübergehenden Verbindungsfehler versucht der Socket die Verbindung automatisch wiederherzustellen.

## WebSocket und WSS

Trage den Host und den **WebSocket-Port des Brokers** in die Felder **Broker-Host** und **Broker-Port** ein. Aktiviere **WebSocket verwenden** und übernimm den Pfad des Brokers. Die Voreinstellung ist `/mqtt`. Für WSS aktiviere zusätzlich **TLS verwenden**. Die Zertifikatsprüfung und ein gegebenenfalls eingerichtetes Klient-Zertifikat gelten auch für WSS.

Der Broker braucht einen WebSocket-Listener mit dem Subprotokoll `mqtt`. Schlägt der Verbindungsaufbau fehl, zeigt **Verbindung** im Klienten an, ob bereits die TLS-Verbindung oder erst der WebSocket-Aufbau gescheitert ist. [MQTT‑5-Spezifikation, Abschnitt 6](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

## Broker-Umleitungen

Aktiviere **Broker-Umleitungen folgen**, wenn der konfigurierte Broker andere Broker als Verbindungsziel vorgeben darf. Diese Option ist standardmäßig aus. Der Klient verwendet am Ziel dieselben MQTT-Zugangsdaten. Der Socket übernimmt die TLS-Einstellungen und den WebSocket-Pfad und wendet die aktivierte Hostnamenprüfung auf den Zielhost an.

Der Broker kann eine Umleitung beim Anmelden (`CONNACK`) oder beim Trennen einer laufenden Sitzung (`DISCONNECT`) vorgeben. Aus der Server Reference wählt der Socket die erste gültige, bisher unbesuchte Adresse. Er akzeptiert Hostnamen und IP-Adressen mit optionalem Port, bei IPv6 beispielsweise `[2001:db8::1]:8883`. Ohne Port übernimmt er den Port der aktuellen Verbindung. Er folgt höchstens fünf Umleitungen pro Kette. [MQTT‑5-Spezifikation, Abschnitt 4.11](https://docs.oasis-open.org/mqtt/mqtt/v5.0/mqtt-v5.0.html)

Bei `0x9C` bleibt die Umleitung vorübergehend, auch wenn weitere Ziele in der Kette folgen. Nach einer späteren Unterbrechung versucht der Socket wieder den regulären Broker. Besteht die Kette ausschließlich aus dauerhaften Umleitungen (`0x9D`), merkt sich der Socket das Ziel nach erfolgreicher MQTT-Anmeldung auch über einen Symcon-Neustart hinweg. Um wieder zum ursprünglich eingetragenen Broker zu wechseln, deaktiviere die Option und übernimm die Änderung. Änderungen an Host, Port, Transportart oder WebSocket-Pfad setzen die gespeicherte Umleitung ebenfalls zurück.

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](../LICENSE).
Für die eingebundene Go-Standardbibliothek gelten die [Go-Lizenz](runtime/GO-LICENSE) und die [Patentfreigabe](runtime/GO-PATENTS).
Für die eingebundene WebSocket-Bibliothek gilt die [Lizenz von coder/websocket](runtime/CODER-WEBSOCKET-LICENSE).

## Spenden

In der Instanzkonfiguration öffnet das PayPal-Logo unter **Spenden / Schenkung** die PayPal.Me-Seite des Autors.

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://www.paypal.me/BurkhardKneiseler)
