# Lokale Beobachtung bereits empfangener Nachrichten

## Kontext

Mehrere Anwendungen benötigen den letzten Wert eines Topics. Ein zweites Abonnement kann zusätzliche Zustellungen auslösen. Bereits laufende Installationen sollen ohne Änderung der Verbindungen und der Abonnements weiterarbeiten.

## Entscheidung

Der Client wertet geprüfte MQTT-Filter nach der Freigabe eingehender Publikationen unter der vorhandenen Sitzungssperre aus. Er verwaltet pro Instanz eine begrenzte Liste benannter Filter und eine separate, ebenfalls begrenzte Liste empfangener Nachrichten. Ein Topic belegt für alle passenden Beobachter zusammen einen Platz. Der Beginn der Beobachtung bestimmt, welche Leser einen Eintrag sehen. Leere und binäre Nutzdaten werden unverändert in Hex übergeben. Die Ablaufzeit gilt auch beim Lesen. Beim Verwerfen einer Sitzung werden die Nachrichten gelöscht. Die Filter gelten bis zur Abmeldung oder zum Ende des Symcon-Prozesses.

Die Anwendungsbibliothek registriert ihre Filter beim Start und bei Bedarf erneut. Sie entscheidet über die Bedeutung von Topic, Nutzdaten und Löschmeldungen. Die Zigbee2MQTT-Discovery kann für vor der Registrierung empfangene Meldungen während des Übergangs den bisherigen Index ergänzend lesen. Beobachtete Zustände haben Vorrang. Die Geräteverfügbarkeit verwaltet ausschließlich die Zigbee2MQTT-Bridge.

## Folgen

Die Bibliotheken können unabhängig aktualisiert werden. Die bestehende Spezialfunktion bleibt für ältere Versionen verfügbar. Über ihre spätere Entfernung wird gesondert entschieden. Eine Beobachtung kann ohne vorherige Registrierung keine früheren Nutzdaten rekonstruieren. Bei vollem Speicher oder fehlenden Nachrichten entscheidet der Aufrufer, wie er mit unbekannten Werten umgeht.
