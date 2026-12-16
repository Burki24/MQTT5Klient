# Lokale Beobachtung bereits empfangener Nachrichten

## Kontext

Mehrere Anwendungen benötigen den letzten Wert eines Topics. Ein zweites Abonnement kann zusätzliche Zustellungen auslösen. Bereits laufende Installationen sollen ohne Änderung der Verbindungen und der Abonnements weiterarbeiten.

## Entscheidung

Der Client wertet geprüfte MQTT-Filter nach der Freigabe eingehender Publikationen unter der vorhandenen Sitzungssperre aus. Er verwaltet pro Instanz eine begrenzte Liste benannter Filter und eine separate, ebenfalls begrenzte Liste empfangener Nachrichten. Ein Topic belegt für alle passenden Beobachter zusammen einen Platz. Der Beginn der Beobachtung bestimmt, welche Leser einen Eintrag sehen. Leere und binäre Nutzdaten werden unverändert in Hex übergeben. Die Ablaufzeit gilt auch beim Lesen. Beim Verwerfen einer Sitzung werden die Nachrichten gelöscht. Die Filter gelten bis zur Abmeldung oder zum Ende des Symcon-Prozesses.

Die Anwendungsbibliothek registriert ihre Filter beim Start und bei Bedarf erneut. Sie entscheidet über die Bedeutung von Topic, Nutzdaten und Löschmeldungen. Die Geräteverfügbarkeit verwaltet ausschließlich die Zigbee2MQTT-Bridge.

## Übergang in der 1.x-Reihe

Die veröffentlichte Funktion `MOSQ5_GetZigbeeBridgeTopics` ist veraltet. Ältere Module rufen sie ohne vorherige Registrierung auf. Ihr Verhalten bleibt im Adapter `LegacyDiscovery` erhalten, einschließlich der Prüfung der bisherigen Statusmeldungen, der Reihenfolge und der Begrenzung auf 256 Einträge. Es gibt keine Warnung bei einem Aufruf. Der frühere Index wird durch denselben Nachrichtenpuffer wie bei den lokalen Beobachtern mit einem eigenen Speicherbudget ersetzt. Er nutzt keine öffentlichen Beobachterplätze. Das getrennte Budget von höchstens 896 KiB berücksichtigt die bisherigen Grenzen von 1024 Bytes pro Topic und Nutzdatenfeld sowie die Hex-Darstellung und Metadaten. Speicher wird erst mit passenden Meldungen belegt.

`MOSQ5_GetObservedMessages` liefert wie bisher nur Daten seit der Registrierung. Die explizite Abfrage `MOSQ5_GetTopicObserverSnapshot` liest zusätzlich bereits vorhandene Nachrichten, die zum registrierten Filter passen. Sie berücksichtigt alle lokalen Beobachter derselben Instanz einschließlich des Übergangsadapters. Bei Überschneidungen hat die regulär beobachtete Meldung Vorrang. Abgelaufene Einträge entfallen auch beim Lesen. Beim Verwerfen der Sitzung werden beide Speicher geleert. Ein Snapshot löst weder einen Brokerzugriff noch eine erneute Zustellung aus.

Zigbee2MQTT wertet den Snapshot selbst aus. Eine erfolgreiche leere Antwort ist verbindlich. Bei älteren Schnittstellen oder fehlgeschlagener Registrierung stehen die bisherige Beobachtung und die Abfrage für ältere Clients als Rückfallwege zur Verfügung.

## Folgen und spätere Entfernung

Die Bibliotheken können unabhängig aktualisiert oder auf den vorherigen Stand zurückgesetzt werden. GUIDs, Instanzen, Properties, Attribute, Abonnements, Variablen und Ereignisse bleiben erhalten. Es gibt keine Migration persistierter Daten. Flüchtige Meldungen können nach einem Neustart erst wieder gelesen werden, wenn der Klient sie empfängt.

Eine Entfernung des Adapters kommt frühestens in einer angekündigten Hauptversion infrage. Zuvor müssen die unterstützten Discovery-Versionen ohne die alte Funktion arbeiten und die frühzeitige Erfassung beim Start sowie bei späterer Installation ohne vorhandene Bridge nachgewiesen sein. Ein Snapshot enthält nur Meldungen, die bereits jemand beobachtet hat. Vor der Entfernung sind bekannte Module und Skripte erneut zu prüfen und externe Nutzer über den Wechsel zu informieren. Ohne diese Nachweise bleibt der Adapter erhalten.
