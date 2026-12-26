.. _rename-lufox:

===========================================
Umstieg von nr_http_guard auf lf_http_guard
===========================================

HTTP Guard hat einen neuen Namen. Die Releases der Reihen 0.1 und 0.2 heißen
:literal:`netresearch/nr-http-guard` und haben den Extension-Schlüssel
:literal:`nr_http_guard`. Ab Version 0.3.0 heißt das Paket
:literal:`lufox/lf-http-guard` und hat den Extension-Schlüssel
:literal:`lf_http_guard`.

Für Composer und das TYPO3 Extension Repository (TER) ist der neue Name eine
andere Extension. Eine Installation von :literal:`nr_http_guard` erhält deshalb
keine Version ab 0.3.0, auch keine Sicherheitskorrekturen daraus, bis das
Projekt umsteigt. Diese Seite beschreibt den Umstieg. Eine neue Installation
beginnt mit :ref:`installation`.

.. _rename-lufox-names:

Alte und neue Namen
===================

.. list-table:: Namen vor und nach dem Umstieg
    :header-rows: 1
    :widths: 28 36 36

    * - Name
      - Reihen 0.1 und 0.2
      - Ab 0.3.0
    * - Composer-Paket
      - :literal:`netresearch/nr-http-guard`
      - :literal:`lufox/lf-http-guard`
    * - Extension-Schlüssel
      - :literal:`nr_http_guard`
      - :literal:`lf_http_guard`
    * - Policy unter :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']`
      - :php:`['nr_http_guard']`
      - :php:`['lf_http_guard']`
    * - Log-Einstellungen unter :php:`$GLOBALS['TYPO3_CONF_VARS']['LOG']`
      - :php:`['Netresearch']['HttpGuard']`
      - :php:`['Lufox']['HttpGuard']`
    * - Hostliste für die Clients von HTTP Guard unter
        :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['allowed_hosts']`
      - :php:`['nr_http_guard']`
      - :php:`['lf_http_guard']`
    * - Komponente im Entscheidungsprotokoll
      - :literal:`Netresearch.HttpGuard`
      - :literal:`Lufox.HttpGuard`
    * - Namespace der öffentlichen PHP-Interfaces
      - :php:`Netresearch\HttpGuard`
      - :php:`Lufox\HttpGuard`
    * - Namespace des TYPO3-Adapters
      - :php:`Netresearch\NrHttpGuard`
      - :php:`Lufox\LfHttpGuard`
    * - Schlüssel in :literal:`HTTP.handler`
      - :literal:`nr/http-guard-boundary`, :literal:`nr/http-guard-terminal`
      - :literal:`lf/http-guard-boundary`, :literal:`lf/http-guard-terminal`
    * - Identifier des Event-Listeners
      - :literal:`nr-http-guard/register`
      - :literal:`lf-http-guard/register`

Die Optionen der Policy, die Ursachencodes, die Felder eines
Entscheidungsereignisses und die Befehle :literal:`http-guard:*` behalten ihre
Namen. Dieselbe Policy hat unter beiden Namen dieselbe Policyrevision.

.. _rename-lufox-steps:

Eine Installation umstellen
===========================

Das erste Release mit dem neuen Namen verhält sich auch in einigen Punkten
anders. Zuerst :ref:`security-versions` und das :ref:`changelog` lesen und ein
Staging-System vor dem Live-System umstellen. In einer klassischen Installation
werden die Befehle meist mit :file:`typo3/sysext/core/bin/typo3` aufgerufen.
Ohne Kommandozeile oder ohne Zugriff auf PHP-FPM auch
:ref:`rename-lufox-buttons` lesen.

1.  Die :literal:`policyRevision` notieren, die die alte Version meldet:

    .. code-block:: bash
        :caption: Vor dem Umstieg

        vendor/bin/typo3 http-guard:config-check

2.  Das Projekt nach den alten Namen durchsuchen:

    .. code-block:: bash
        :caption: Code und Einstellungen eines Composer-Projekts mit altem Namen

        grep -rnE 'nr[-_/]http[-_]guard|Netresearch[^A-Za-z]+(Nr)?HttpGuard' \
            composer.json config packages
        grep -rnE "['\"]Netresearch['\"]" config packages

    In einer klassischen Installation liegen Einstellungen und Extensions unter
    :file:`typo3conf/`. HTTP Guard selbst dabei auslassen, denn beide Versionen
    enthalten alte Namen:

    .. code-block:: bash
        :caption: Dieselbe Suche in einer klassischen Installation

        grep -rnE 'nr[-_/]http[-_]guard|Netresearch[^A-Za-z]+(Nr)?HttpGuard' \
            --exclude-dir=nr_http_guard --exclude-dir=lf_http_guard \
            typo3conf/system typo3conf/ext
        grep -rnE "['\"]Netresearch['\"]" \
            --exclude-dir=nr_http_guard --exclude-dir=lf_http_guard \
            typo3conf/system typo3conf/ext

3.  Die Policy unter dem neuen Schlüssel eintragen, meist in
    :file:`config/system/additional.php`. Ihr Inhalt bleibt gleich. Jede Version
    liest ihren eigenen Schlüssel, deshalb können während des Umstiegs beide
    vorhanden sein:

    .. code-block:: php
        :caption: Unterhalb der Policy in config/system/additional.php

        if (isset($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'])) {
            $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] =
                $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];
        }

    In einem Projekt ohne eigene Policy haben diese Zeilen keine Wirkung. Bis
    Schritt 8 eine Policy nur oberhalb dieser Zeilen ändern, unter dem alten
    Schlüssel.

    Ergänzen oder ändern andere Dateien einen Teil der Policy, etwa die
    :file:`ext_localconf.php` einer Extension, diesen Teil dort unter beiden
    Schlüsseln eintragen. Die neue Version startet nicht, solange der alte
    Schlüssel eine Option enthält, die im neuen fehlt oder dort einen anderen
    Wert hat; siehe :ref:`rename-lufox-refusal`.

4.  Diese Einstellungen auch unter dem neuen Namen eintragen. Die neue Version
    beachtet die alten nicht, und **nichts meldet das**:

    *   Log-Einstellungen, wenn das Entscheidungsprotokoll einen eigenen Writer
        hat. Ein Writer unter :php:`['LOG']['Netresearch']['HttpGuard']` oder,
        für alle Extensions des Anbieters, unter :php:`['LOG']['Netresearch']`
        erhält keine Ereignisse mehr.
    *   Eine Hostliste unter
        :php:`['HTTP']['allowed_hosts']['nr_http_guard']`. Sie beschränkt die
        Clients von HTTP Guard nicht mehr.
    *   Die Komponente in den Filtern der Log-Auswertung.

5.  Die Namespaces in PHP-Code, :file:`Services.yaml` und Tests umbenennen, die
    die Interfaces verwenden. Das neue Paket enthält keine Aliase für die alten
    Klassennamen, und ein vergessener Name verursacht oft keinen Fehler: Ein
    :php:`catch`-Block greift nicht mehr, oder ein ersetzter Service bleibt ohne
    Wirkung.

    Auch die Schlüssel aus :literal:`HTTP.handler` und den Identifier des
    Event-Listeners ändern, wo der eigene Code sie nennt, zum Beispiel in
    :php:`before('nr/http-guard-terminal', ...)` oder in :php:`after` eines
    eigenen Listeners. Mit dem alten Schlüssel scheitert jede Anfrage dieses
    Clients, und ein Listener, der vor der Registrierung eine Anfrage sendet,
    kann jede Seite mit dem Status 500 enden lassen.

    Eine Abhängigkeit vom alten Paket in :file:`composer.json` und
    :file:`ext_emconf.php` der eigenen Extensions ebenfalls ändern. Sonst meldet
    Composer einen Konflikt, und der Extension Manager aktiviert wieder die alte
    Version. In einer klassischen Installation diese Änderungen während Schritt
    6 vornehmen.

6.  Die Extension austauschen.

    In einem Composer-Projekt das Ergebnis zusammen mit den Schritten 3 bis 5
    ausliefern:

    .. code-block:: bash
        :caption: Das Paket in einem Composer-Projekt austauschen

        composer remove --no-update netresearch/nr-http-guard
        composer require lufox/lf-http-guard:^0.3
        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Composer installiert nicht beide Pakete zugleich. Meldet es einen Konflikt,
    benötigt ein anderes Paket noch das alte, und
    :literal:`composer why netresearch/nr-http-guard` nennt es. Dieses Paket im
    selben Befehl :literal:`composer require` aktualisieren.

    In einer klassischen Installation ein Wartungsfenster verwenden, weil keine
    Anfrage geprüft wird, solange keine der beiden Versionen aktiv ist. Erhält
    das Live-System seine Dateien von einem Staging-System, stattdessen
    :ref:`rename-lufox-copy` folgen. Sonst diese Reihenfolge einhalten:

    1.  Den Cronjob des TYPO3-Schedulers anhalten. TYPO3 kann einen fälligen
        Task abschalten, dessen Befehl oder Klasse fehlt, und nach dem Umstieg
        meldet das nichts.
    2.  Im Extension Manager die eigenen Extensions deaktivieren, die die
        Interfaces verwenden. Mit ihnen kann TYPO3 seinen Service-Container
        nicht bauen, solange HTTP Guard fehlt.
    3.  :literal:`nr_http_guard` deaktivieren.
    4.  :literal:`lf_http_guard` aus dem TER installieren und aktivieren.
    5.  Die eigenen Extensions wie in Schritt 5 ändern, PHP-FPM neu laden und
        die Extensions wieder aktivieren. Ohne das Neuladen kann OPcache noch
        die frühere :file:`ext_emconf.php` der eigenen Extension enthalten, und
        TYPO3 aktiviert dann :literal:`nr_http_guard` wieder.
    6.  :literal:`extension:setup` und :literal:`cache:flush` ausführen.
    7.  Den Cronjob wieder starten. Lief er in der Zwischenzeit, im
        Backend-Modul des Schedulers nach abgeschalteten Tasks suchen.

    In einer anderen Reihenfolge kann jede Seite mit dem Status 500 enden, und
    der Extension Manager öffnet sich nicht mehr: wenn einer eigenen Extension
    HTTP Guard fehlt oder wenn beide Versionen aktiv sind, was TYPO3 nicht
    verhindert. Dann die Einträge der eigenen Extensions aus
    :file:`typo3conf/PackageStates.php` entfernen und, wenn beide Versionen dort
    stehen, auch den Eintrag :literal:`lf_http_guard`. PHP-FPM neu laden,
    :literal:`cache:flush` ausführen und in der richtigen Reihenfolge
    fortfahren.

7.  PHP-FPM und alle langlebigen Worker neu starten, dann eine Seite öffnen und
    das Ergebnis prüfen. Endet die Seite mit dem Status 500,
    :literal:`cache:flush` ausführen und PHP-FPM noch einmal neu starten:

    .. code-block:: bash
        :caption: Nach dem Umstieg

        vendor/bin/typo3 http-guard:config-check
        vendor/bin/typo3 http-guard:doctor

    :literal:`policyRevision` muss den Wert aus Schritt 1 haben. Bei einem
    anderen Wert ändert noch eine Datei die Policy nur unter dem alten
    Schlüssel, zum Beispiel indem sie ein Profil entfernt. :literal:`doctor`
    muss im Modus :literal:`enforce` mit dem Exitcode 0 enden. Danach
    :ref:`zwei echte Anfragen senden <installation-check-request>` und die
    abgelehnte im Entscheidungsprotokoll suchen. Die Suche aus Schritt 2
    wiederholen: Nur die Einstellungen aus den Schritten 3 und 4 dürfen noch
    einen alten Namen haben.

8.  :literal:`nr_http_guard` in der Policy selbst in :literal:`lf_http_guard`
    umbenennen und die Zeilen aus Schritt 3 löschen, denn sie kopieren die
    Policy nur. Die Teile unter dem alten Schlüssel aus anderen Dateien und die
    alten Einstellungen aus Schritt 4 entfernen. :literal:`cache:flush`
    ausführen, weil TYPO3 die Dateien :file:`ext_localconf.php`
    zwischenspeichert, und danach :literal:`http-guard:config-check` noch
    einmal:

    *   :literal:`policySource` muss :literal:`EXTCONF.lf_http_guard` sein, in
        einem Projekt ohne eigene Policy :literal:`default`.
    *   :literal:`policyRevision` muss weiterhin den Wert aus Schritt 1 haben.
    *   :literal:`misplacedPolicies` muss leer sein. Bis dahin nannte die
        Warnung den alten Schlüssel.

    In einer klassischen Installation außerdem die inaktive Extension
    :literal:`nr_http_guard` im Extension Manager entfernen.

.. _rename-lufox-copy:

Dateien von einem Staging-System kopieren
=========================================

Erhält das Live-System einer klassischen Installation seine Dateien von einem
Staging-System, auf dem der Umstieg erledigt ist, treten diese Schritte an die
Stelle von Schritt 6. Ein Wartungsfenster verwenden, denn in der Zwischenzeit
können Seiten mit dem Status 500 enden:

1.  Den Cronjob des TYPO3-Schedulers anhalten.
2.  :file:`typo3conf/ext`, :file:`typo3conf/autoload` und die Einstellungen aus
    den Schritten 3 und 4 kopieren. Den Ordner
    :file:`typo3conf/ext/nr_http_guard` auf dem Live-System behalten, bis der
    nächste Schritt erledigt ist, auch wenn das Staging-System ihn nicht mehr
    hat.
3.  **Ganz zuletzt** :file:`typo3conf/PackageStates.php` kopieren. In dieser
    Datei steht die Liste der aktiven Extensions. Sind auf dem Live-System
    andere Extensions aktiv als auf dem Staging-System, die Datei des
    Live-Systems und die Ordner dieser Extensions behalten. Darin nur den
    Eintrag :literal:`nr_http_guard` durch :literal:`lf_http_guard` ersetzen,
    den Schlüssel und den Pfad, und danach :literal:`dumpautoload` ausführen.
4.  PHP-FPM neu laden, dann :literal:`extension:setup` und
    :literal:`cache:flush` ausführen.
5.  Den Cronjob wieder starten und mit Schritt 7 fortfahren.

Startet TYPO3, während :file:`PackageStates.php` eine Extension nennt, deren
Ordner fehlt, auch für einen Befehl oder einen Cronjob, entfernt es die
Extension dauerhaft aus der Datei, und die Website läuft dann ohne sie. Fehlt
der Eintrag :literal:`nr_http_guard` aus diesem Grund, den neuen von Hand
ergänzen:

.. code-block:: php
    :caption: Eintrag in der Liste von typo3conf/PackageStates.php

    'lf_http_guard' => [
        'packagePath' => 'typo3conf/ext/lf_http_guard/',
    ],

Verlangt eine andere aktive Extension die fehlende in ihrer
:file:`ext_emconf.php`, behält TYPO3 den Eintrag und bricht stattdessen ab:
Jeder Befehl und das Install Tool enden mit einem Fehler. Den Eintrag dann von
Hand ersetzen, wie in Schritt 3.

Ohne :file:`PackageStates.php` endet jede Seite mit dem Status 500 oder führt
zum Install Tool. Die Datei kopieren, bevor sich dort jemand anmeldet. Sonst
schreibt das Install Tool eine neue, die weder HTTP Guard noch die eigenen
Extensions nennt, und die Website läuft dann ohne sie. Ohne
:file:`typo3conf/autoload` endet jede Seite mit dem Status 500, bis der Befehl
:literal:`dumpautoload` gelaufen ist.

Prüft OPcache die Dateien nicht (:literal:`opcache.validate_timestamps=0`) und
lässt sich PHP-FPM nicht neu laden, die Dateien nicht kopieren: Jede Seite würde
mit dem Status 500 enden, bis jemand PHP-FPM neu lädt. Dann den Extension
Manager verwenden, wie in Schritt 6.

.. _rename-lufox-buttons:

Ohne Kommandozeile oder ohne Zugriff auf PHP-FPM
================================================

Das Backend und das Install Tool ersetzen die TYPO3-Befehle dieser Seite, auch
auf dem Rückweg. :ref:`installation-update` zeigt, wie sich das Install Tool
öffnen lässt, selbst wenn jede Seite mit dem Status 500 endet, und was zu tun
ist, wenn eine seiner Schaltflächen mit einem Fehler endet.

.. list-table:: Ersatz für die Befehle
    :header-rows: 1
    :widths: 36 64

    * - Befehl oder Schritt
      - Ersatz
    * - PHP-FPM neu laden oder neu starten
      - :guilabel:`Alle Caches leeren` im Cache-Menü oben im Backend. Das leert
        OPcache. Endet das Backend mit dem Status 500, mit dem Install Tool
        fortfahren.
    * - :literal:`cache:flush`
      - :guilabel:`Flush cache` im Install Tool, zweimal
    * - :literal:`extension:setup`
      - :guilabel:`Analyze Database Structure` im Install Tool
    * - :literal:`dumpautoload`
      - :guilabel:`Dump autoload` im Install Tool. OPcache bemerkt geänderte
        Dateien nicht sofort. So lange warten, wie
        :literal:`opcache.revalidate_freq` angibt, ohne eigene Einstellung 2
        Sekunden: nach einer Änderung an :file:`PackageStates.php` vor dieser
        Schaltfläche und danach vor der nächsten. Endet dann trotzdem jede Seite
        mit dem Status 500, warten, noch einmal :guilabel:`Dump autoload`
        wählen, wieder warten und danach zweimal :guilabel:`Flush cache` wählen.
    * - :literal:`http-guard:config-check` mit der alten Version
      - Das Feld :literal:`policyRevision` eines Ereignisses im
        Entscheidungsprotokoll. Ohne eigenen Log-Writer enthält das Log unter
        :file:`typo3temp/var/log/` nur abgelehnte Anfragen. Gibt es keine, eine
        auslösen, zum Beispiel wie in :ref:`developer-testing-staging`.
    * - :literal:`http-guard:config-check` mit der neuen Version
      - :guilabel:`Policyrevision` in der :ref:`control-center`. Die anderen
        Werte aus Schritt 8 stehen nur in der Ausgabe des Befehls. Ohne ihn die
        Dateien nach dem alten Schlüssel durchsuchen.
    * - :literal:`http-guard:doctor`
      - Der Kasten oben in der :ref:`control-center`. Er sagt, ob Anfragen
        geschützt sind.

.. _rename-lufox-back:

Zur alten Version zurückkehren
==============================

Die Extension, den eigenen Code und den Dependency-Lock gemeinsam
wiederherstellen, wie :ref:`operations-rollback` beschreibt. Bis Schritt 8 sind
die alten Einstellungen noch vorhanden, und die alte Version liest sie. Nach
Schritt 8 zuerst die Policy wieder unter dem alten Schlüssel ablegen, neben dem
neuen, und die Einstellungen aus Schritt 4 unter ihren alten Namen. Das gilt
auch für ein Live-System, das seine Einstellungen von einem Staging-System nach
Schritt 8 erhalten hat. Ohne sie verwendet die alte Version ihre Standard-Policy
statt der des Projekts.

In einer klassischen Installation den Cronjob des Schedulers anhalten und
Schritt 6 im Extension Manager rückwärts durchführen: die eigenen Extensions
deaktivieren, :literal:`lf_http_guard` deaktivieren, :literal:`nr_http_guard`
aktivieren, den eigenen Code wiederherstellen, PHP-FPM neu laden, die eigenen
Extensions wieder aktivieren, :literal:`cache:flush` ausführen und den Cronjob
wieder starten.

Werden stattdessen die Dateien zurückkopiert, sie aus einer Sicherung des
Live-Systems nehmen, weil auf einem anderen System andere Extensions aktiv sein
können. Die Reihenfolge aus :ref:`rename-lufox-copy` einhalten: den Cronjob
anhalten, :file:`typo3conf/ext`, :file:`typo3conf/autoload` und die
Einstellungen aus den Schritten 3 und 4 kopieren, ohne den Ordner
:file:`lf_http_guard` zu löschen, und erst danach
:file:`typo3conf/PackageStates.php` kopieren. PHP-FPM neu laden,
:literal:`cache:flush` ausführen und den Cronjob wieder starten. Derselbe
Abschnitt sagt, was zu tun ist, wenn eine dieser Dateien fehlt.

Am Ende PHP-FPM und alle Worker neu starten. :literal:`http-guard:config-check`
muss die :literal:`policyRevision` aus Schritt 1 zeigen. Weicht der Wert ab,
liest die alte Version die Policy nicht oder nur zum Teil. Dann prüfen, unter
welchen Schlüsseln die Einstellungen stehen.

.. _rename-lufox-refusal:

Der alte Schlüssel stoppt TYPO3
===============================

In zwei Fällen stoppt HTTP Guard TYPO3 mit :literal:`configuration_invalid`, und
jede Seite endet mit dem Status 500:

*   Der alte Schlüssel enthält eine Option, die im neuen fehlt oder dort einen
    anderen Wert hat. Die Reihenfolge in einer Liste zählt nicht, und eine
    Option, die nur ihren Standardwert wiederholt, auch nicht.
*   Der neue Schlüssel hat keinen Wert, zum Beispiel weil eine Zeile den alten
    Schlüssel kopiert, obwohl es ihn nicht mehr gibt.

Was nur der neue Schlüssel enthält, zum Beispiel ein weiteres Profil, stoppt
TYPO3 nicht. Das zeigt nur die :literal:`policyRevision`, die Schritt 7
vergleicht.

In zwei seltenen Fällen startet TYPO3 ebenfalls, obwohl eine Regel des Projekts
fehlt, und nur die :literal:`policyRevision` zeigt es:

*   Die Policy wurde zum neuen Schlüssel verschoben statt kopiert, und eine
    andere Datei kürzt eine Liste eines Profils nur unter dem alten Schlüssel.
*   Der neue Schlüssel hat keinen Wert, und eine Extension ergänzt darunter
    ihren eigenen Teil.

Die Meldung steht im TYPO3-Log, und die Befehle zeigen sie an. Sie nennt die
ersten drei Optionen mit ihrem Pfad, zum Beispiel
:literal:`endpoints.acme-feed`; :literal:`http-guard:config-check` listet alle
auf. HTTP Guard startet weder mit dem Rest der Policy noch mit der
Standardpolicy: Es fehlten Profile, :literal:`deniedCidrs` oder andere Regeln
des Projekts, und niemand würde es bemerken.

Die genannten Optionen auch unter dem neuen Schlüssel eintragen, und zwar in der
Datei, die sie setzt: :file:`config/system/additional.php` oder die
:file:`ext_localconf.php` einer Extension. Ist die Policy unter dem neuen
Schlüssel schon vollständig, stattdessen den alten Schlüssel entfernen. Eine
Änderung an :file:`config/system/additional.php` wirkt sofort, eine Änderung an
einer :file:`ext_localconf.php` nach :literal:`cache:flush`. Muss TYPO3 wieder
starten, bevor die Ursache gefunden ist, hilft die
:ref:`Notfall-Policy <configuration-recovery>`.
