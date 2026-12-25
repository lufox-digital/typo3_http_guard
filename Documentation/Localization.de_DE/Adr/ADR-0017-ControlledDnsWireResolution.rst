.. _adr-0017:

==============================================================
ADR-0017: Kontrollierte DNS-Abfragen für den Standard-Resolver
==============================================================

:Status: Angenommen
:Datum: 2026-10-10
:Ablösung: ADR-0005 nur hinsichtlich der Wahl des Standard-Resolvers.

.. _adr-0017-context:

Kontext
=======

:ref:`adr-0005` verlangt eine vollständige geprüfte Adressmenge, die an die
Verbindung gebunden wird. Der historische Vorschlag nennt zusätzlich
:literal:`dns_get_record()` und dessen fehlende harte Unterbrechbarkeit.
Für die aktuelle Umsetzung sind Auflösungsweg, Antwortprüfung und
Zeitgrenzen ausdrücklich kontrolliert. Ein stiller Fallback auf NSS, die
Hosts-Datei oder Suchdomänen würde ein anderes Ziel oder eine andere
Vertrauensbasis einführen.

.. _adr-0017-decision:

Entscheidung
============

:literal:`LibraryServiceFactory` verdrahtet :literal:`StaticThenDnsResolver`
mit :literal:`WireDnsQuery`. Nur explizite statische Policy-Einträge umgehen
die DNS-Abfrage; ihre Adressen unterliegen weiterhin der Policy. Alle übrigen
Namen werden als absolute FQDN mit A-, AAAA- und CNAME-Abfragen aufgelöst.
Es gibt keinen stillen Fallback auf NSS, :file:`/etc/hosts` oder Suchdomänen.

Das Wire-Backend verwendet numerische, vertrauenswürdige Nameserver aus
:file:`/etc/resolv.conf`, das erst bei der ersten DNS-Abfrage gelesen wird.
Höchstens drei Nameserver sind zulässig. Bekannte Direktiven werden erkannt,
ihre Such- und NSS-Semantik wird aber nicht übernommen. Unbekannte oder
ungültige Serverkonfiguration wird abgelehnt.

:literal:`DnsPacketCodec` prüft unter anderem Transaktions-ID, Frage,
Antwortstatus, Typen, Längen und Kompressionsgrenzen. Nur bei einer gültigen
Antwort mit gesetztem TC-Bit wird dieselbe Frage innerhalb derselben
Abfragefrist über TCP mit Längenpräfix wiederholt. Eine erneut abgeschnittene
oder nicht überprüfbare Antwort ergibt keine nutzbare Auflösung. Der Resolver
folgt der vollständigen CNAME-Kette und begrenzt die Zahl der Hops und
Adressen.
:literal:`NativeOperation` wandelt native Warnungen und Notices in feste
Fehler um, ohne deren ursprünglichen Text offenzulegen.

Die Standardfrist beträgt eine Sekunde je Nameserver und Abfrage.
Positive Einträge im DNS-Cache gelten höchstens fünf Sekunden und nie länger
als die kleinste verbleibende TTL der Kette; auch bei ihrer Verwendung werden
die Adressen erneut anhand der Policy geprüft.
Die vollständige Adressprüfung und das Verbindungspinning aus ADR-0005
bleiben unverändert verbindlich. Dieser ADR ersetzt ausschließlich dessen
historische Wahl von :literal:`dns_get_record()` als Standardweg.

.. _adr-0017-alternatives:

Verworfene Alternativen
=======================

* **dns_get_record als unbeschränktes Standardbackend:** liefert keine
  vergleichbare ausdrückliche Kontrolle der hier verwendeten Abfragefristen.
* **NSS, Hosts-Datei oder Suchdomänen still hinnehmen:** erweitert den geprüften
  Auflösungsweg und kann abweichende Ziele liefern.
* **Nur gefährliche Adressen ausfiltern oder bei DNS-Fehlern weitermachen:**
  verletzt die vollständige Adressprüfung aus ADR-0005.
* **TCP nach jedem UDP-Fehler:** erweitert den Fallback über den ausdrücklich
  geprüften Fall einer abgeschnittenen Antwort hinaus.

.. _adr-0017-consequences:

Konsequenzen
============

Die DNS-Auflösung läuft nachvollziehbar und mit festen Grenzen ab, bleibt aber
eigener Netzwerkverkehr zu vertrauenswürdigen Resolvern. Der Guard sperrt nicht
den gesamten Netzwerkverkehr des PHP-Prozesses. NSS-spezifische Namen brauchen
eine ausdrückliche statische Zuordnung oder einen dafür geprüften Resolver.
Ein vertrauenswürdiger Nameserver darf zur privaten Infrastruktur gehören;
das erlaubt keinen HTTP-Zugriff auf private Ziele. DNS-Vertrauensbasis und
Policy für das anschließende HTTP-Ziel haben unterschiedliche Aufgaben.

Drei Nameserver, neun Namen in der maximalen CNAME-Kette und drei Abfragetypen
können nacheinander theoretisch bis zu 81 Sekunden dauern, zuzüglich des lokalen
Overheads. Das ist keine garantierte Gesamtfrist für Anwendung und HTTP. Ein
SDK-Timeout garantiert nicht, dass die DNS-Auflösung abgebrochen wird.
Eigene Resolver bleiben vertrauenswürdige interne Erweiterungen und müssen
vollständige, begrenzte und verifizierbare Antworten liefern.

.. _adr-0017-verification:

Quellen und Nachweis
====================

Die Umsetzung steht in :file:`Classes/HttpGuard/WireDnsQuery.php`,
:file:`Classes/HttpGuard/DnsPacketCodec.php`,
:file:`Classes/HttpGuard/StaticThenDnsResolver.php` und
:file:`Classes/HttpGuard/NativeOperation.php` sowie
:file:`Classes/Service/LibraryServiceFactory.php`. Der aktuelle Umfang und
die Fristen stehen unter :ref:`security-dns`.

:file:`Tests/HttpGuard/Unit/Policy/WireDnsQueryTest.php` prüft die Wiederholung
über TCP bei abgeschnittenen Antworten, numerische Nameserver, die Fristen bei
nicht antwortenden Nameservern und dass die Serverkonfiguration erst bei der
ersten Abfrage gelesen wird.
:file:`Tests/HttpGuard/Unit/Policy/WireIoBoundaryContractTest.php` und
:file:`Tests/HttpGuard/Unit/Policy/DnsWireBoundaryContractTest.php` prüfen
Grenzfälle bei I/O und DNS-Paketen. Die Kontakte zum Ziel prüft
:file:`Tests/HttpGuard/Integration/DnsPolicyTransportTest.php` getrennt davon.
Die bereits aufgezeichneten Ergebnisse mit Angabe des Quellstands stehen unter
:ref:`verification-report`; dieser ADR belegt keinen neuen Testlauf.

.. _adr-0017-reassessment-trigger:

Anlass für Neubewertung
=======================

Neue Resolverprotokolle, eine NSS-Integration, ein anderer Umgang mit
Suchdomänen oder Änderungen an Fristen und Caching erfordern eine neue Bewertung
der Vertrauensbasis und neue Nachweise. Auch bei einem anderen Backend müssen
alle Adressen geprüft und die Verbindung an die geprüften Adressen gebunden
werden.
