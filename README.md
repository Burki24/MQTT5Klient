# Mosquitto Broker

[![License](https://img.shields.io/badge/License-PolyForm%20Noncommercial%201.0.0-brightgreen.svg)](LICENSE)

Diese Symcon-Bibliothek stellt einen lokalen Eclipse-Mosquitto-Broker für MQTT 5 und MQTT 3.1.1 bereit. Installation und Bedienung erfolgen in der Verwaltungskonsole.

## Voraussetzungen

- Symcon ab 9.0 auf Windows x64 oder Raspberry Pi OS ab Bookworm mit `arm64` oder `armhf`
- Internetzugang des Symcon-Dienstes für die Installation

## Installation und Einrichtung

Binde die Bibliothek über **Module Control** ein und lege eine Instanz **Mosquitto Broker** an. Die [Anleitung zur Instanz](MosquittoBroker/README.md) beschreibt die Einrichtung und den Betrieb.

Die [Änderungshistorie](CHANGELOG.md) listet neue Funktionen.

## Lizenz

Der Quellcode des Symcon-Moduls steht unter der [PolyForm Noncommercial License 1.0.0](LICENSE). Die eigenen Lizenztexte von Eclipse Mosquitto liegen nach der Installation im Laufzeitordner des Brokers.
