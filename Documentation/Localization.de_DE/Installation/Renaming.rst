.. _rename-lufox:

===========================================
Umstieg von nr_http_guard auf lf_http_guard
===========================================

HTTP Guard hat einen neuen Namen. Die Releases 0.1.0 bis 0.1.5 wurden als
:literal:`netresearch/nr-http-guard` mit dem Extension-Schlüssel
:literal:`nr_http_guard` veröffentlicht. Jedes spätere Release heißt
:literal:`lufox/lf-http-guard` und hat den Extension-Schlüssel
:literal:`lf_http_guard`.

Für Composer und das TYPO3 Extension Repository (TER) ist der neue Name eine
andere Extension. Eine Installation von :literal:`nr_http_guard` erhält deshalb
keine Updates mehr, auch keine Sicherheitskorrekturen, und nichts stellt sich
von selbst um. Diese Seite beschreibt den Umstieg. Eine neue Installation
beginnt mit :ref:`installation`.

.. _rename-lufox-names:

Alte und neue Namen
===================

.. list-table:: Namen vor und nach dem Umstieg
    :header-rows: 1
    :widths: 28 36 36

    * - Name
      - Bis 0.1.5
      - Spätere Releases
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

        grep -rnE 'nr[-_/]http[-_]guard|HttpGuard' composer.json config packages

3.  Die Policy unter dem neuen Schlüssel eintragen, meist in
    :file:`config/system/additional.php`. Ihr Inhalt bleibt gleich. Jede Version
    liest nur ihren eigenen Schlüssel, deshalb können während des Umstiegs beide
    vorhanden sein:

    .. code-block:: php
        :caption: config/system/additional.php während des Umstiegs

        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] =
            $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];

4.  Die Log-Einstellungen umbenennen, wenn das Entscheidungsprotokoll einen
    eigenen Writer hat, ebenso die Komponente in den Filtern der
    Log-Auswertung. Ein Writer unter :php:`['Netresearch']['HttpGuard']` erhält
    **keine Ereignisse mehr**, und nichts meldet das.

5.  Die Namespaces in PHP-Code, :file:`Services.yaml` und Tests umbenennen, die
    die Interfaces verwenden. Das neue Paket enthält keine Aliase für die alten
    Klassennamen.

6.  Die Extension austauschen.

    In einem Composer-Projekt das Ergebnis zusammen mit den Schritten 3 bis 5
    ausliefern:

    .. code-block:: bash
        :caption: Das Paket in einem Composer-Projekt austauschen

        composer remove --no-update netresearch/nr-http-guard
        composer require lufox/lf-http-guard:^0.1
        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Composer installiert nicht beide Pakete zugleich. Meldet es einen Konflikt,
    benötigt ein anderes Paket noch das alte;
    :literal:`composer why netresearch/nr-http-guard` nennt es.

    In einer klassischen Installation ein Wartungsfenster verwenden, weil
    zwischen den ersten beiden Schritten keine Anfrage geprüft wird:
    :literal:`nr_http_guard` im Extension Manager deaktivieren,
    :literal:`lf_http_guard` aus dem TER installieren und aktivieren, dann
    :literal:`extension:setup` und :literal:`cache:flush` ausführen. TYPO3
    selbst verhindert nicht, dass beide Extensions aktiv sind. Dann endet jede
    Seite mit dem Status 500, und keine der beiden lässt sich deaktivieren:
    den Eintrag :literal:`lf_http_guard` aus
    :file:`typo3conf/PackageStates.php` entfernen, :literal:`cache:flush`
    ausführen und wieder mit der alten beginnen.

7.  PHP-FPM und alle langlebigen Worker neu starten, dann das Ergebnis prüfen:

    .. code-block:: bash
        :caption: Nach dem Umstieg

        vendor/bin/typo3 http-guard:config-check
        vendor/bin/typo3 http-guard:doctor

    :literal:`policyRevision` muss den Wert aus Schritt 1 haben, und
    :literal:`doctor` muss im Modus :literal:`enforce` mit dem Exitcode 0 enden.
    Danach :ref:`zwei echte Anfragen senden <installation-check-request>` und
    die abgelehnte im Entscheidungsprotokoll suchen.

8.  Den alten Schlüssel aus der Konfiguration entfernen. Bis dahin nennen ihn
    beide Befehle in der Warnung :literal:`misplacedPolicies`.

.. _rename-lufox-refusal:

Nur mit dem alten Schlüssel startet TYPO3 nicht
===============================================

Steht eine Policy nur unter :php:`['EXTCONF']['nr_http_guard']`, stoppt HTTP
Guard TYPO3 mit :literal:`configuration_invalid`, und jede Seite endet mit dem
Status 500. Das TYPO3-Log und die Befehle nennen den Schlüssel, der umzubenennen
ist. Die Standardpolicy ist kein Ersatz: Sie enthält weder die Profile noch
:literal:`deniedCidrs` noch andere Regeln des Projekts, und niemand würde ihren
Wegfall bemerken. Den Weg zurück beschreibt :ref:`configuration-recovery`.
