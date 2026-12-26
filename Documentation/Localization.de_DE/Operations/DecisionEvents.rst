.. _operations-logging:
.. _operations-events:

====================================
Referenz der Entscheidungsereignisse
====================================

Ein Entscheidungsereignis ist der Datensatz, den HTTP Guard schreibt,
wenn es eine ausgehende Anfrage oder eine Verbindung eines
:ref:`Verbindungsprofils <connections>` bewertet. Die Ereignisse gehen an das
Logging-Framework von TYPO3 mit der Komponente
:literal:`Netresearch.HttpGuard` und der Meldung
:literal:`Outbound HTTP policy decision`. Die folgenden Felder bilden die
Daten des Logeintrags. Diese Seite beschreibt die Ereignisversion 1. Wie
die Ereignisse geleitet, ausgewertet und aufbewahrt werden, beschreibt
:ref:`admin-auditing`.

.. _operations-events-example:

Beispiele
=========

Die Beispiele sind echte Ereignisse, geschrieben vom :php:`FileWriter`
von TYPO3. Der Writer stellt den JSON-Daten den Zeitstempel, die
Logstufe, die Request-ID von TYPO3 und die Komponente voran. Die Request-ID
im ersten Beispiel ist ein Platzhalter.

.. code-block:: text
    :caption: Eine abgelehnte Anfrage an eine Metadatenadresse (eine Zeile)

    Sun, 06 Dec 2026 00:27:36 +0000 [WARNING] request="a1b2c3d4e5f67" component="Netresearch.HttpGuard": Outbound HTTP policy decision - {"version":1,"time":"2026-12-06T00:27:36.442+00:00","mode":"enforce","decision":"deny","reasonCode":"address_forbidden","profileId":null,"policyRevision":"0aee8c94190a539cb3abbaf2abd709df4fbe295982ccda656f6bb45b5b301cb2","addressClass":"metadata_hard_deny","scheme":"http","port":80,"resolverSource":"literal","correlationId":"359d4f961607fdb56801950c","host":"771750c67029a57d87d07506f4beb75b47e375adc18acaf903aa8e317db070a1"}

.. code-block:: json
    :caption: Daten einer erlaubten Anfrage eines gebundenen Clients

    {"version":1,"time":"2026-12-06T00:27:36.446+00:00","mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-orders","policyRevision":"0aee8c94190a539cb3abbaf2abd709df4fbe295982ccda656f6bb45b5b301cb2","addressClass":"loopback","scheme":"http","port":18081,"resolverSource":"static","correlationId":"dd66854a7280b420bb8a84c4","host":"36f38db715bb2661e6d87c28c4dff63aedd5741399a231b13b14b2b811530147"}

.. _operations-events-fields:

Felder
======

.. list-table:: Felder eines Entscheidungsereignisses, Version 1
    :header-rows: 1
    :widths: 22 18 60

    * - Feld
      - Typ
      - Bedeutung
    * - :literal:`version`
      - integer
      - Version des Ereignisformats, derzeit :literal:`1`.
    * - :literal:`time`
      - string
      - Zeitpunkt der Entscheidung mit Millisekunden und UTC-Offset.
    * - :literal:`mode`
      - string
      - :literal:`enforce`, :literal:`observe` oder :literal:`disabled`.
    * - :literal:`decision`
      - string
      - :literal:`allow`, :literal:`deny`, :literal:`would_deny` oder
        :literal:`unverifiable`.
    * - :literal:`reasonCode`
      - string oder null
      - :literal:`null` bei :literal:`allow`, sonst ein Code aus
        :ref:`operations-reasons`.
    * - :literal:`profileId`
      - string oder null
      - ID des Endpunktprofils eines gebundenen Clients oder des
        Verbindungsprofils, :literal:`null` bei gewöhnlichen Anfragen und
        Public Fetch.
    * - :literal:`policyRevision`
      - string
      - Revision der Policy, die die Entscheidung getroffen hat.
    * - :literal:`addressClass`
      - string
      - Klasse aller Adressen des Ziels: :literal:`mixed`, wenn sie zu
        mehreren Klassen gehören, :literal:`unknown`, wenn keine Adresse
        klassifiziert wurde.
    * - :literal:`scheme`
      - string oder null
      - :literal:`http` oder :literal:`https`; bei einer Verbindung das
        Schema ihres Profils, zum Beispiel :literal:`ftpes` oder
        :literal:`ssh`.
    * - :literal:`port`
      - integer oder null
      - Zielport, auch bei Standardports.
    * - :literal:`resolverSource`
      - string
      - :literal:`literal` für eine IP-Adresse in der URL,
        :literal:`static` für einen Eintrag in
        :literal:`resolver.staticHosts`, :literal:`dns` für eine
        DNS-Antwort, :literal:`none`, wenn nichts aufgelöst wurde.
    * - :literal:`correlationId`
      - string
      - Zufällige Kennung, die alle Ereignisse einer Anfrage teilen, zum
        Beispiel ihr :literal:`allow` und die spätere Ablehnung ihres
        Redirects, ebenso alle Ereignisse einer Dateiübertragung oder eines
        Socket-Aufrufs. Ein Redirect, dem Guzzle folgt, ist eine eigene Anfrage
        mit einer eigenen Kennung. Der Guard erzeugt den Wert selbst und
        übernimmt ihn nie aus der Anfrage. Die Kennung hat 24
        Hexadezimalziffern. Bei einer Anfrage, die ein Log-Writer sendet,
        während er ein solches Ereignis schreibt, sind es 26, und eine Kennung
        mit 28 Ziffern gehört zu einer Anfrage, die vielleicht eine von diesen
        ist; siehe :ref:`api-nested-requests-send`.
    * - :literal:`host`
      - string, optional
      - Zielhost: ein HMAC-SHA256-Wert bei :literal:`logging.hostMode`
        :literal:`hash` mit Schlüssel, der kanonische Hostname bei
        :literal:`plain`. Das Feld fehlt ohne Schlüssel und bei
        Entscheidungen, die fallen, bevor das Ziel geparst wurde.

Ein Ereignis enthält nie den Pfad, die Query, die vollständige URL,
Header, Cookies, den Body, Zugangsdaten, die Pfade von Zertifikaten oder
Schlüsseln oder die aufgelösten IP-Adressen.

.. _operations-events-decisions:

Entscheidungen und Logstufen
============================

.. list-table:: Werte der Entscheidung
    :header-rows: 1
    :widths: 20 15 65

    * - Entscheidung
      - Logstufe
      - Bedeutung
    * - :literal:`allow`
      - info
      - Die Policy hat den Versuch erlaubt. Das bedeutet nicht, dass die
        Anfrage erfolgreich war: Ein Verbindungsfehler, ein TLS-Fehler
        oder ein Timeout kann folgen. Wird nur gemäß
        :literal:`logging.allowedSampleRate` protokolliert.
    * - :literal:`deny`
      - warning
      - Die Anfrage wurde abgelehnt und nicht an das abgelehnte Ziel
        gesendet. Bei :literal:`redirect_forbidden` wurde entweder ein
        Redirect empfangen und ihm nicht gefolgt, dann war die
        vorangehende Anfrage gesendet und beantwortet, oder die Anfrage
        wurde vor dem Senden abgelehnt, weil ihre Option
        :literal:`allow_redirects` ungültig ist oder
        :literal:`redirects.max` überschreitet. Das Ereignis zeigt nicht,
        welcher Fall vorliegt. :literal:`transport_unsupported` kann auf
        eine Antwort folgen, wenn die verbundene Adresse nicht zu den
        geprüften Adressen passt; Versionen bis 0.1.5 protokollieren für
        eine solche Anfrage höchstens das Ereignis :literal:`allow`.
    * - :literal:`would_deny`
      - warning
      - Modus :literal:`observe`: Die Anfrage würde im Modus
        :literal:`enforce` abgelehnt. Sie wurde gesendet. Bei
        :literal:`redirect_forbidden` wurde eine Redirect-Antwort
        empfangen, die der Modus :literal:`enforce` ablehnen würde; ob die
        Anfrage dem Redirect folgt, entscheidet Guzzle. Ebenso eine Anfrage,
        die eine Middleware zwischen den beiden Guard-Handlern so ändert, dass
        der Modus :literal:`enforce` sie ablehnt: anderer Origin
        (:literal:`authority_mismatch`), ersetzte Optionen
        (:literal:`grant_invalid`) oder eine Methode, ein Body oder ein Header,
        den Public Fetch nicht erlaubt (:literal:`option_forbidden`). Ebenso
        eine Anfrage, die ohne den Guard gesendet wurde, weil sie vor dessen
        Registrierung kam oder weil eine Extension die Handler-Liste geändert
        hat (:literal:`configuration_invalid`); siehe :ref:`security-coverage`.
        Versionen bis 0.1.5 melden keines der drei. Version 0.2.0 meldet den
        Redirect, die Anfrage ohne den Guard aber nur nach dem Start von TYPO3.
    * - :literal:`unverifiable`
      - warning
      - Die Entscheidung ließ sich nicht abschließen. Modus
        :literal:`observe`: Der Hostname konnte nicht aufgelöst werden,
        die Anfrage verwendet Optionen, die der kontrollierte Transport nicht
        unterstützt, oder sie folgt mehr Redirects, als
        :literal:`redirects.max` erlaubt. :literal:`http-guard:policy-check`
        protokolliert diese Entscheidung in jedem Modus, wenn die
        Namensauflösung fehlschlägt. Eine Anfrage im Modus
        :literal:`enforce` erhält diese Entscheidung nie: Ein nicht
        auflösbarer Hostname wird als :literal:`deny` mit
        :literal:`resolution_unverified` protokolliert.

Jeder Versuch wird einzeln bewertet. Eine Anfrage, die Redirects folgt,
erzeugt ein Ereignis je Schritt. Im Modus :literal:`observe` kann ein Schritt
mehr als ein Ereignis erzeugen: ein zweites Ereignis :literal:`unverifiable`
zu seinen Anfrageoptionen, ein Ereignis :literal:`would_deny` zu dem Redirect,
mit dem er beantwortet wurde, und, bei einem RequestFactory-Aufruf, dessen URL
an der Prüfung der Roh-URL scheitert, eine zweite Entscheidung. Bei
Zugangsdaten in der URL oder einem anderen Schema als HTTP oder HTTPS ist es
dasselbe Ereignis :literal:`would_deny` noch einmal. Bei einer URL, die beim
Parsen repariert wird, etwa mit einem Backslash, einem Leerzeichen oder einem
Port mit führender Null, ist es die Entscheidung für die reparierte URL, zum
Beispiel :literal:`would_deny` mit :literal:`address_forbidden`. Die Prüfung
der Roh-URL läuft, bevor die Anfrage existiert, deshalb hat ihr Ereignis eine
andere :literal:`correlationId`. Zählungen aus einer Beobachtungsphase
enthalten solche Aufrufe deshalb mehrfach. Im Modus :literal:`enforce` kann
eine Middleware des Projekts, die synchron auf die Anfrage wartet, zwei
Ereignisse für eine Ablehnung verursachen. Ereignisse außer :literal:`allow`
werden durch :literal:`logging.denyRateLimitPerMinute` je PHP-Prozess
begrenzt; siehe :ref:`configuration-logging`.

Die Tabelle oben beschreibt HTTP-Anfragen. Welche Vorgänge eines Clients für
Dateiübertragungen oder eines Sockets ein Ereignis auslösen und mit welcher
Entscheidung, beschreibt :ref:`connections-operations-events`.

.. _operations-events-address-classes:

Adressklassen
=============

.. list-table:: Werte von addressClass
    :header-rows: 1
    :widths: 40 60

    * - Wert
      - Adressen
    * - :literal:`ordinary_global_unicast`
      - Öffentliche Internetadressen.
    * - :literal:`private_ipv4`
      - :literal:`10.0.0.0/8`, :literal:`172.16.0.0/12`,
        :literal:`192.168.0.0/16`.
    * - :literal:`shared_cgnat`
      - :literal:`100.64.0.0/10`.
    * - :literal:`unique_local_ipv6`
      - :literal:`fc00::/7`.
    * - :literal:`loopback`
      - :literal:`127.0.0.0/8`, :literal:`::1`.
    * - :literal:`link_local`
      - :literal:`169.254.0.0/16`, :literal:`fe80::/10`.
    * - :literal:`metadata_hard_deny`
      - :literal:`169.254.169.254`, :literal:`fd00:ec2::254`,
        :literal:`100.100.100.200`.
    * - :literal:`platform_hard_deny`
      - :literal:`168.63.129.16`.
    * - :literal:`multicast`
      - :literal:`224.0.0.0/4`, :literal:`ff00::/8`.
    * - :literal:`documentation`, :literal:`benchmark`,
        :literal:`discard`, :literal:`special_purpose`,
        :literal:`transition_or_translation`,
        :literal:`reserved_or_broadcast`,
        :literal:`unspecified_or_this_network`
      - Adressbereiche für besondere Zwecke aus den IANA-Registern.
    * - :literal:`unallocated_or_non_global_ipv6`
      - IPv6-Adressen außerhalb der zugewiesenen globalen
        Unicast-Präfixe.
    * - :literal:`mixed`
      - Die Adressen des Ziels gehören zu mehr als einer Klasse.
    * - :literal:`unknown`
      - Vor der Entscheidung wurde keine Adresse klassifiziert.

Die vollständige Liste der Netze ist die versionierte Regeldatei
:file:`Resources/Private/HttpGuard/data/security-corpus/address-rules.json`.

.. _operations-events-missing:

Wann Felder oder Ereignisse fehlen
==================================

*   Ablehnungen mit den folgenden Ursachencodes enthalten
    :literal:`"addressClass":"unknown"` und
    :literal:`"resolverSource":"none"`: :literal:`invalid_target`,
    :literal:`scheme_forbidden`, :literal:`proxy_unsupported`,
    :literal:`option_forbidden`, :literal:`authority_mismatch`,
    :literal:`redirect_forbidden`, :literal:`grant_invalid`,
    :literal:`transport_unsupported`, :literal:`configuration_invalid` und
    :literal:`endpoint_mismatch` bei falschem Origin oder falscher Methode. Die
    :literal:`correlationId` führt zu dem Ereignis derselben Anfrage, das die
    Adressklasse nennt, wenn es eines gibt.
*   Schema, Host und Port nennen den Server der Anfrage; bei einem abgelehnten
    Redirect ist das der Server, der ihn gesendet hat. Sie fehlen, wenn der
    Guard schon die URL ablehnt, mit :literal:`invalid_target` oder
    :literal:`scheme_forbidden`. In Versionen bis 0.2.0 fehlen sie außerdem
    immer, wenn die Guard-Middlewares oder der Transport eine Anfrage ablehnen,
    zum Beispiel mit :literal:`redirect_forbidden` oder
    :literal:`option_forbidden`.
*   Ein Ereignis mit :literal:`grant_invalid` für ein abgelaufenes
    Endpunktprofil nennt das Profil in :literal:`profileId`; Versionen bis 0.2.0
    schreiben dort :literal:`null`. Ereignisse der Clients für
    Verbindungsprofile nennen immer das Profil, dessen Schema und dessen Port,
    auch wenn das Profil abgelaufen ist.
*   Kein Ereignis entsteht bei einem Fehler, der auftritt, bevor eine Anfrage
    oder eine Verbindung existiert:

    *   :php:`forEndpoint()` lehnt ein unbekanntes Profil oder im Modus
        :literal:`enforce` ein abgelaufenes Profil mit :literal:`grant_invalid`
        ab.
    *   :php:`forEndpoint()` oder Public Fetch kann seinen Client nicht
        erzeugen, weil TYPO3 noch startet oder die Handler-Liste geändert wurde
        (:literal:`configuration_invalid`).
    *   Public Fetch lehnt eine andere Methode als :literal:`GET` oder
        :literal:`HEAD` ab.
    *   Die Verbindungs-Factory lehnt ein unbekanntes Profil ab, oder
        :php:`TransferCredentials` lehnt einen Benutzernamen oder ein Passwort
        mit :literal:`option_forbidden` ab.

*   Im Modus :literal:`disabled` wird kein Ereignis geschrieben, außer
    für :literal:`http-guard:policy-check` und
    :literal:`http-guard:connection-check` und für eine Anfrage, die mit
    :literal:`configuration_invalid` abgelehnt wird, weil nach dem Start von
    TYPO3 die Handler-Liste geändert oder die :php:`RequestFactory` ersetzt
    wurde.
*   Eine Anfrage, die Guzzle selbst ablehnt, zum Beispiel weil eine Option
    den falschen Typ hat, erreicht den Guard nicht und hinterlässt kein
    Ereignis; siehe :ref:`operations-reasons`. Dasselbe gilt für eine Anfrage,
    die TYPO3 wegen :literal:`HTTP.allowed_hosts` ablehnt: Der Aufrufer
    erhält eine :php:`GuzzleHttp\Promise\RejectionException`.
*   Ereignisse mit einer anderen Entscheidung als :literal:`allow` werden
    verworfen, sobald ihre Zahl je Minute und PHP-Prozess
    :literal:`logging.denyRateLimitPerMinute` überschreitet. Die Zähler
    enthalten sie trotzdem; siehe
    :ref:`operations-events-counters`.
*   Entscheidungen über Anfragen, die ein Log-Writer sendet, während er ein
    Ereignis schreibt, zählt der Guard nur: Der Writer würde sich sonst ohne
    Ende selbst aufrufen. Lehnt die Policy den Log-Server ab, steht eine
    Ablehnung je Minute im Log. Eine andere Grenze gilt, wenn der Guard nicht
    erkennt, ob eine Anfrage vom Log-Writer stammt; siehe
    :ref:`api-nested-requests-send`.
*   Ein Log-Writer, der fehlschlägt, ändert nie eine Entscheidung, weder beim
    Schreiben eines Ereignisses noch, wenn TYPO3 ihn nicht erzeugen kann, zum
    Beispiel weil die Logdatei einem anderen Benutzer gehört. Das Ereignis geht
    verloren, der Fehler wird nur im Reporter gezählt, und beim nächsten
    Ereignis folgt ein neuer Versuch. Keine Meldung nennt die Ursache: Nach der
    Einrichtung prüfen, ob eine abgelehnte Anfrage einen Eintrag hinterlässt;
    siehe :ref:`admin-auditing-routing`. In Versionen bis 0.1.5 stoppt ein
    Log-Writer, der sich nicht erzeugen lässt, TYPO3; siehe
    :ref:`security-versions`.

.. _operations-events-counters:

Zähler
======

Der Reporter zählt jede Entscheidung nach Modus, Entscheidung,
Ursachencode und Profil-ID, auch Entscheidungen, die wegen der Stichprobe
oder der Ratenbegrenzung nicht protokolliert werden. Diese Zähler
existieren nur im Speicher des PHP-Prozesses und enden mit ihm; HTTP Guard
speichert sie nicht und stellt sie nicht bereit. Um sie zentral auszuwerten,
benötigt ein Projekt eine eigene Metrik-Anbindung.

Zahlen über die Zeit liefern zwei andere Quellen: Die :ref:`control-center`
zählt jede Entscheidung in der Datenbank, sobald ein Administrator das
eingeschaltet hat, und :ref:`admin-auditing-analysis` wertet die
protokollierten Ereignisse aus.
