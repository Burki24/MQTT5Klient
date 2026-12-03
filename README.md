# MQTT5Klient

[![Symcon PHP-Modul](https://img.shields.io/badge/Symcon-PHP--Modul-blue)](https://www.symcon.de/)
[![Symcon 9.0+](https://img.shields.io/badge/Symcon-9.0%2B-blue)](library.json)
[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-brightgreen.svg)](LICENSE)
[![Check Style](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/style.yml?query=branch%3Adev)
[![Tests](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml/badge.svg?branch=dev)](https://github.com/Burki24/MQTT5Klient/actions/workflows/tests.yml?query=branch%3Adev)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#spenden)

MQTT5Klient verbindet Symcon mit einem vorhandenen lokalen oder entfernten MQTT‑5-Broker. Die Library enthält den Splitter **MQTT 5 Client** und die I/O-Instanz **MQTT 5 Socket**.

## Voraussetzungen

- Symcon ab 9.0
- Ein erreichbarer MQTT‑5-Broker und bei Bedarf seine Zugangsdaten
- Windows x64 oder Linux x64, ARM64 oder ARMv7 für den mitgelieferten Transportprozess

## Installation und Einrichtung

Binde die Library in Symcon ein und lege einen [MQTT 5 Client](Mqtt5Client/README.md) mit einem [MQTT 5 Socket](Mqtt5Socket/README.md) als Gateway an. Trage Host, Port und die gewählte Verbindung über TCP, TLS, WS oder WSS im Socket ein. Die MQTT-Anmeldung und die Abonnements konfigurierst du im Klienten.

Der Klient unterstützt QoS 0 bis 2, persistente MQTT-Sitzungen, Topic Aliases, die erweiterte Anmeldung per SCRAM-SHA-256 und Broker-Umleitungen. Wer einen lokalen Mosquitto installieren oder verwalten möchte, kann das separate Paket **Mosquitto Broker** verwenden.

## Umstieg vom bisherigen Paket

Bis Testing 0.58 waren Client und Socket in **Mosquitto Broker** enthalten. Die Modul-GUIDs, Eigenschaften, Datenfluss-IDs und Skriptfunktionen bleiben für MQTT5Klient erhalten. Vor dem Paketwechsel ein vollständiges Symcon-Backup erstellen. Beim lokal geprüften Ablauf wird zuerst die bisherige Library durch **Mosquitto Broker** ersetzt und anschließend **MQTT5Klient** installiert. Die Store-Installation wird vor der Freigabe separat geprüft.

## Lizenz

Der Modulquellcode steht unter der [PolyForm Noncommercial License 1.0.0](LICENSE). Die Lizenztexte für Go und den WebSocket-Transport liegen im [Laufzeitordner](Mqtt5Socket/runtime).

## Spenden

Mit einer freiwilligen Spende kannst du die Weiterentwicklung dieses Projekts unterstützen.

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://www.paypal.me/BurkhardKneiseler)
