# Mosquitto Broker

[![Symcon PHP-Modul](https://img.shields.io/badge/Symcon-PHP--Modul-blue)](https://www.symcon.de/)
[![Symcon 9.0+](https://img.shields.io/badge/Symcon-9.0%2B-blue)](library.json)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-brightgreen.svg)](LICENSE)
[![Check Style](https://github.com/Burki24/Symcon_Mosqitto/actions/workflows/style.yml/badge.svg?branch=dev)](https://github.com/Burki24/Symcon_Mosqitto/actions/workflows/style.yml?query=branch%3Adev)
[![Tests](https://github.com/Burki24/Symcon_Mosqitto/actions/workflows/tests.yml/badge.svg?branch=dev)](https://github.com/Burki24/Symcon_Mosqitto/actions/workflows/tests.yml?query=branch%3Adev)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#spenden)

Diese Symcon-Bibliothek stellt einen lokalen Eclipse-Mosquitto-Broker für MQTT 5 und MQTT 3.1.1 bereit. MQTT‑5-Bridges verbinden Broker-Instanzen. Mit dem eigenen MQTT‑5-Klienten kann Symcon Nachrichten senden und empfangen. Installation und Bedienung erfolgen in der Verwaltungskonsole.

## Voraussetzungen

- Symcon ab 9.0 auf Windows x64, Raspberry Pi OS ab Bookworm mit `arm64` oder `armhf` oder SymOS auf einer SymBox mit `arm64`
- Internetzugang des Symcon-Dienstes für die Installation

## Installation und Einrichtung

Binde die Bibliothek über **Module Control** ein und lege die benötigten Instanzen an.

- [Mosquitto Broker](MosquittoBroker/README.md) installiert und verwaltet einen Broker oder übernimmt eine unterstützte Installation auf demselben System. Die Übernahme unter Windows, auf dem Raspberry Pi und unter SymOS umfasst unterstützte TLS-Anschlüsse, weitere MQTT-Listener und native Bridges. In der Konsole lassen sich MQTT-Konten und Topic-Rechte verwalten sowie vorhandene ACL-Dateien importieren.
- [MQTT 5 Client](Mqtt5Client/README.md) verwaltet die MQTT‑5-Sitzung und den Nachrichtenaustausch mit einem lokalen oder entfernten Broker. Abonnements lassen sich auch aus Skripten ändern. Eine optionale Offline-Nachricht meldet einen Verbindungsabbruch.
- [MQTT 5 Socket](Mqtt5Socket/README.md) stellt als I/O-Instanz die Verbindung für den MQTT‑5-Klienten über TCP, TLS, WS oder WSS her.

Die [Änderungshistorie](CHANGELOG.md) listet neue Funktionen.

## Lizenz

Der Quellcode des Symcon-Moduls steht unter der [PolyForm Noncommercial License 1.0.0](LICENSE). Die eigenen Lizenztexte von Eclipse Mosquitto liegen nach der Installation im Laufzeitordner des Brokers.

## Spenden

Mit einer freiwilligen Spende kannst du die Weiterentwicklung dieses Projekts unterstützen.

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://www.paypal.me/BurkhardKneiseler)
