<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\Controller;

use Closure;
use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\CsvExporter;
use Netresearch\NrHttpGuard\Analysis\HealthInterface;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Backend\View\ExportPresenter;
use Netresearch\NrHttpGuard\Backend\View\LabelsInterface;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use Netresearch\NrHttpGuard\Backend\View\ModuleViewInterface;
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * The "HTTP Guard" backend module: a read-only control center for outbound connections.
 *
 * The module is registered for administrators and the backend checks that before it calls
 * an action. Every action checks it again, so that a changed registration cannot open it.
 * Nothing in here changes the policy or the statistics; filters arrive as request arguments
 * and are validated by ViewQuery before use. The backend stores the period that a user chose
 * last with the settings of that user, filters are only part of the address.
 */
#[AsController]
final readonly class ControlCenterController
{
    /** Rows of the list on the overview. */
    public const TOP_ROWS = 5;

    /** More rows than an analysis can produce: an export is never cut on its own. */
    private const ALL_ROWS = 1_000_000;

    public function __construct(
        private ControlCenter $center,
        private HealthInterface $health,
        private Presenter $presenter,
        private ExportPresenter $exports,
        private Wording $wording,
        private ModuleViewInterface $view,
        private LabelsInterface $labels,
        private LinksInterface $links,
        private CsvExporter $csv,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    public function overviewAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $query = new ViewQuery($this->query($request)->period);

        return $this->view->render(
            $request,
            'ControlCenter/Overview',
            $this->presenter->header(LinksInterface::VIEW_OVERVIEW, $query),
            $this->presenter->overview(
                $query,
                health: $this->health->report(),
                totals: $this->center->totals(),
                trend: $this->center->trend($query->period),
                violations: $this->center->violations($query, self::TOP_ROWS),
                profiles: $this->center->profiles($query, self::ALL_ROWS),
                // Last, because it also tells whether one of the queries above failed.
                storage: $this->center->storage(),
            ),
        );
    }

    public function extensionsAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->list($request, LinksInterface::VIEW_EXTENSIONS, function (ViewQuery $query): array {
            $page = $this->center->extensions($query);

            return $this->presenter->extensions($query, $this->center->storage($page->total === 0), $page);
        });
    }

    public function destinationsAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->list($request, LinksInterface::VIEW_DESTINATIONS, function (ViewQuery $query): array {
            $page = $this->center->destinations($query);

            return $this->presenter->destinations($query, $this->center->storage($page->total === 0), $page, $this->center->callerLabels($query->period));
        });
    }

    public function violationsAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->list($request, LinksInterface::VIEW_VIOLATIONS, function (ViewQuery $query): array {
            $page = $this->center->violations($query, names: $this->wording->reasons());

            return $this->presenter->violations($query, $this->center->storage($page->total === 0), $page, $this->center->callerLabels($query->period));
        });
    }

    public function profilesAction(ServerRequestInterface $request): ResponseInterface
    {
        return $this->list($request, LinksInterface::VIEW_PROFILES, function (ViewQuery $query): array {
            $page = $this->center->profiles($query);

            return $this->presenter->profiles($query, $this->center->storage($page->total === 0), $page, $this->center->callerLabels($query->period));
        });
    }

    /** Sends every row of a list view, with its filters and sorting, as a CSV file. */
    public function exportAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $view  = $request->getQueryParams()['view'] ?? null;
        $query = $this->query($request)->withPage(1);
        $page  = match ($view) {
            LinksInterface::VIEW_EXTENSIONS   => $this->center->extensions($query, self::ALL_ROWS),
            LinksInterface::VIEW_DESTINATIONS => $this->center->destinations($query, self::ALL_ROWS),
            LinksInterface::VIEW_VIOLATIONS   => $this->center->violations($query, self::ALL_ROWS, $this->wording->reasons()),
            LinksInterface::VIEW_PROFILES     => $this->center->profiles($query, self::ALL_ROWS),
            default                           => null,
        };
        if (!$page instanceof ResultPage || !is_string($view)) {
            return $this->refuse(400);
        }
        $storage = $this->center->storage(false);
        if (!$storage['available'] && ($storage['enabled'] || $storage['table'])) {
            // A file without rows would say that there was nothing to report.
            return $this->refuse(503);
        }
        $file = $this->exports->file($view, $query, $page, $this->center->span($query->period) + [
            'site'     => $this->site(),
            'mode'     => $storage['guardMode'],
            'revision' => $storage['policyRevision'],
        ]);
        $excel = ($request->getQueryParams()['format'] ?? null) === 'excel';

        return $this->responses
            ->createResponse()
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $file['name'] . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream($this->csv->render($file['header'], $file['rows'], $excel)));
    }

    /**
     * A list view. A submitted filter form is answered with the address of the filtered list, so
     * that reload, the back button and a bookmark show the same rows.
     *
     * @param LinksInterface::VIEW_*                 $view
     * @param Closure(ViewQuery):array<string,mixed> $variables
     */
    private function list(ServerRequestInterface $request, string $view, Closure $variables): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $form = $request->getParsedBody();
        if (is_array($form) && $form !== []) {
            $query = $this->query($request, $form)->withPage(1);

            return $this->responses->createResponse(303)->withHeader('Location', $this->links->to($view, $query->arguments()));
        }
        $query = $this->query($request);

        return $this->view->render($request, 'ControlCenter/List', $this->presenter->header($view, $query), $variables($query));
    }

    /**
     * Filters, sorting and page from the request. Without a period in it, the one that the user
     * chose last applies.
     *
     * @param array<array-key,mixed> $form
     */
    private function query(ServerRequestInterface $request, array $form = []): ViewQuery
    {
        $settings = $request->getAttribute('moduleData');

        return ViewQuery::fromInput(
            $form + $request->getQueryParams(),
            Period::fromInput($settings instanceof ModuleData ? $settings->get('period') : null),
        );
    }

    private function site(): string
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $system        = is_array($configuration) ? $configuration['SYS'] ?? null : null;
        $name          = is_array($system) ? $system['sitename'] ?? null : null;

        return is_string($name) ? $name : '';
    }

    private function refuse(int $status): ResponseInterface
    {
        return $this->responses
            ->createResponse($status)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream($this->labels->get(match ($status) {
                403     => 'error.forbidden',
                503     => 'error.unreadable',
                default => 'error.request',
            })));
    }

    private function administrator(): bool
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication && $user->isAdmin();
    }
}
