.. _verification-history:

======================================
Historische Nachweise und ihre Grenzen
======================================

.. _verification-original-report:

Unveränderter ursprünglicher Prüfbericht
========================================

Der ursprüngliche
`Prüfbericht am Commit 7a3a39b
<https://github.com/lufox-digital/typo3_http_guard/blob/7a3a39bbaa763eb876ff4c9cdc743b689c557590/docs/Pruefbericht.md>`_
bleibt mit seinen Quellständen, Locks und Archivversionen erhalten. Die
vollständige englische Fassung im Handbuch enthält alle Messwerte und
Verweise. Das Verschieben oder Übersetzen des Berichts ist kein neuer
Testlauf.

Die damalige Matrix für das eine Paket prüft zwölf Kombinationen aus PHP und SDK mit jeweils
126 Tests und 2.180 Assertions sowie 18 gezielte Sicherheitsmutanten.
Die echte Composer-Core-Matrix umfasst 168 Prozesse, 140 Bootstrap-Prüfungen
und 156 Offline-Nachweise ohne zusätzliche Kontakte. Die damaligen
klassischen Core-Archive 13.4.35 und 14.3.7 umfassen separat 84 Prozesse,
70 Bootstrap-Prüfungen und 78 Offline-Nachweise. Das damalige Extension-ZIP
enthält 106 Dateien. Seine erneute Installation liefert zusätzliche
70 Bootstrap-Prüfungen, die nicht zur 252-Prozess-Matrix gerechnet werden.
Diese Zahlen schließen erwartete Ablehnungen durch den Guard ohne Zielkontakt ein;
die Bezeichnungen der unveränderten Originalberichte bleiben erhalten.

.. _verification-historical-evidence:

Frühere Quellstände
===================

Die Ergebnisse der Architekturprobe G0, des früheren Kerns aus zwei Paketen
und der vollständigen Vault-Suiten gelten nur für ihre jeweiligen Quellstände.
Sie wurden mit dem heutigen Quellstand aus einem Paket nicht erneut
ausgeführt. Die historischen Manifeste enthalten die ursprünglichen Pfade und
Hashes; der Layoutplan ordnet sie dem späteren Aufbau zu.

.. _verification-limits:

Messgrenzen und frühere Freigabeannahmen
========================================

Der frühere Mikrobenchmark unter WSL verwendet 200 Stichproben, 64
IPv6-Adressen und 128 Profile. p95 beträgt 1,455 ms ohne DNS, Netzwerk und
Logging. Das ist keine Messung auf der benannten CI-Referenz aus T079. Der
separate 4-MiB-Sink-Nachweis prüft tatsächliches Streaming ohne zusätzlichen
Body-Puffer des Guards. Ein Ergebnis ersetzt das andere nicht.

Der damalige Bericht führte eine unabhängige menschliche Prüfung und einen
Pilotbetrieb bei einem Betreiber als noch offene Freigabeschritte auf. Für die
aktuelle Alpha-Arbeit sind beide zurückgestellt und keine zusätzlichen
Freigabebedingungen. Keines von beiden ist bisher abgeschlossen. Version 0.1.1
ist inzwischen auf TER und
Packagist veröffentlicht. Die historischen SVG-Befunde gehören zu den
alten Graphen und belegen keine aktuelle Produktionslücke; die aktuellen
Auditgrenzen stehen unter :ref:`dependency-report-current`.

Die historischen Linux-/PHP-/SDK-Läufe belegen nur die tatsächlich
verwendeten Versionen und Pfade, nicht beliebige spätere Patches,
Hosting-Umgebungen oder unabhängige SDK-Aufrufe. Semantische Kompatibilität
und Laufzeitprüfungen stehen unter :ref:`verification-semantic-support`.
