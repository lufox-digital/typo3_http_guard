.. _rename-lufox:

===========================================
Umstieg von nr_http_guard auf lf_http_guard
===========================================

HTTP Guard hat einen neuen Namen. Die Releases der Reihe 0.1 heißen
:literal:`netresearch/nr-http-guard` und haben den Extension-Schlüssel
:literal:`nr_http_guard`. Ab Version 0.2.0 heißt das Paket
:literal:`lufox/lf-http-guard` und hat den Extension-Schlüssel
:literal:`lf_http_guard`.

Für Composer und das TYPO3 Extension Repository (TER) ist der neue Name eine
andere Extension. Eine Installation von :literal:`nr_http_guard` erhält deshalb
keine Version ab 0.2.0, auch keine Sicherheitskorrekturen daraus, bis das
Projekt umsteigt. Diese Seite beschreibt den Umstieg. Eine neue Installation
beginnt mit :ref:`installation`.

.. _rename-lufox-names:

Alte und neue Namen
===================

.. list-table:: Namen vor und nach dem Umstieg
    :header-rows: 1
    :widths: 28 36 36

    * - Name
      - Reihe 0.1
      - Ab 0.2.0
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

1.  Die :literal:`policyRevision` notieren, die die alte Version meldet:

    .. code-block:: bash
        :caption: Vor dem Umstieg

        vendor/bin/typo3 http-guard:config-check

2.  Das Projekt nach den alten Namen durchsuchen. In einer klassischen
    Installation liegen Einstellungen und Extensions unter
    :file:`typo3conf/`:

    .. code-block:: bash
        :caption: Code und Einstellungen des Projekts mit einem alten Namen

        grep -rnE 'nr[-_/]http[-_]guard|Netresearch[^A-Za-z]+(Nr)?HttpGuard' \
            composer.json config packages
        grep -rn "'Netresearch'" config

3.  Die Policy unter dem neuen Schlüssel eintragen, meist in
    :file:`config/system/additional.php`. Ihr Inhalt bleibt gleich. Jede Version
    liest ihren eigenen Schlüssel, deshalb können während des Umstiegs beide
    vorhanden sein:

    .. code-block:: php
        :caption: Unterhalb der Policy in config/system/additional.php

        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] =
            $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];

    Ergänzen andere Dateien einen Teil der Policy, etwa die
    :file:`ext_localconf.php` einer Extension, diesen Teil dort unter beiden
    Schlüsseln eintragen. Die neue Version startet nicht, solange der alte
    Schlüssel eine Option enthält, die im neuen fehlt; siehe
    :ref:`rename-lufox-refusal`.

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
    Wirkung. Auch eine Abhängigkeit vom alten Paket in :file:`composer.json` und
    :file:`ext_emconf.php` der eigenen Extensions ändern. Sonst meldet Composer
    einen Konflikt, und der Extension Manager aktiviert wieder die alte Version.
    In einer klassischen Installation diese Änderungen während Schritt 6
    vornehmen.

6.  Die Extension austauschen.

    In einem Composer-Projekt das Ergebnis zusammen mit den Schritten 3 bis 5
    ausliefern:

    .. code-block:: bash
        :caption: Das Paket in einem Composer-Projekt austauschen

        composer remove --no-update netresearch/nr-http-guard
        composer require lufox/lf-http-guard:^0.2
        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Composer installiert nicht beide Pakete zugleich. Meldet es einen Konflikt,
    benötigt ein anderes Paket noch das alte, und
    :literal:`composer why netresearch/nr-http-guard` nennt es. Dieses Paket im
    selben Befehl :literal:`composer require` aktualisieren.

    In einer klassischen Installation ein Wartungsfenster verwenden, weil keine
    Anfrage geprüft wird, solange keine der beiden Versionen aktiv ist. Im
    Extension Manager diese Reihenfolge einhalten:

    1.  Die eigenen Extensions deaktivieren, die die Interfaces verwenden. Mit
        ihnen kann TYPO3 seinen Service-Container nicht bauen, solange HTTP
        Guard fehlt.
    2.  :literal:`nr_http_guard` deaktivieren.
    3.  :literal:`lf_http_guard` aus dem TER installieren und aktivieren.
    4.  Die eigenen Extensions wie in Schritt 5 ändern und wieder aktivieren.
    5.  :literal:`extension:setup` und :literal:`cache:flush` ausführen.

    In einer anderen Reihenfolge kann jede Seite mit dem Status 500 enden, und
    der Extension Manager öffnet sich nicht mehr: wenn einer eigenen Extension
    HTTP Guard fehlt oder wenn beide Versionen aktiv sind, was TYPO3 nicht
    verhindert. Dann den Eintrag der eigenen Extension oder den Eintrag
    :literal:`lf_http_guard` aus :file:`typo3conf/PackageStates.php` entfernen,
    :literal:`cache:flush` ausführen und in der richtigen Reihenfolge
    fortfahren.

7.  PHP-FPM und alle langlebigen Worker neu starten, dann das Ergebnis prüfen:

    .. code-block:: bash
        :caption: Nach dem Umstieg

        vendor/bin/typo3 http-guard:config-check
        vendor/bin/typo3 http-guard:doctor

    :literal:`policyRevision` muss den Wert aus Schritt 1 haben, und
    :literal:`doctor` muss im Modus :literal:`enforce` mit dem Exitcode 0 enden.
    Danach :ref:`zwei echte Anfragen senden <installation-check-request>` und
    die abgelehnte im Entscheidungsprotokoll suchen. Die Suche aus Schritt 2
    wiederholen: Nur die Einstellungen aus den Schritten 3 und 4 dürfen noch
    einen alten Namen haben.

8.  :literal:`nr_http_guard` in der Policy selbst in :literal:`lf_http_guard`
    umbenennen und die Zeile aus Schritt 3 löschen, denn sie kopiert die Policy
    nur. Die Teile unter dem alten Schlüssel aus anderen Dateien und die alten
    Einstellungen aus Schritt 4 entfernen. :literal:`cache:flush` ausführen,
    weil TYPO3 die Dateien :file:`ext_localconf.php` zwischenspeichert, und
    danach :literal:`http-guard:config-check` noch einmal:

    *   :literal:`policySource` muss :literal:`EXTCONF.lf_http_guard` sein.
    *   :literal:`policyRevision` muss weiterhin den Wert aus Schritt 1 haben.
    *   :literal:`misplacedPolicies` muss leer sein. Bis dahin nannte die
        Warnung den alten Schlüssel.

    In einer klassischen Installation außerdem die inaktive Extension
    :literal:`nr_http_guard` im Extension Manager entfernen.

.. _rename-lufox-refusal:

Der alte Schlüssel stoppt TYPO3
===============================

In zwei Fällen stoppt HTTP Guard TYPO3 mit :literal:`configuration_invalid`, und
jede Seite endet mit dem Status 500:

*   Der alte Schlüssel enthält eine Option, die im neuen fehlt oder dort einen
    anderen Wert hat.
*   Der neue Schlüssel hat keinen Wert, zum Beispiel weil die Zeile aus
    Schritt 3 noch vorhanden ist, der alte Schlüssel aber nicht mehr.

Das TYPO3-Log und die Befehle nennen die Ursache. HTTP Guard startet weder mit
dem Rest der Policy noch mit der Standardpolicy: Es fehlten Profile,
:literal:`deniedCidrs` oder andere Regeln des Projekts, und niemand würde es
bemerken. Alle Optionen wie in Schritt 3 oder Schritt 8 auf den neuen Schlüssel
übertragen. Eine Änderung an :file:`config/system/additional.php` wirkt sofort,
eine Änderung an einer :file:`ext_localconf.php` nach :literal:`cache:flush`.
