<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\Controller;

use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\CsvExporter;
use Netresearch\NrHttpGuard\Analysis\HealthInterface;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Backend\View\LabelsInterface;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use Netresearch\NrHttpGuard\Backend\View\ModuleViewInterface;
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * The "HTTP Guard" backend module: a read-only control center for outbound connections.
 *
 * The module is registered for administrators and the backend checks that before it calls
 * an action. Every action checks it again, so that a changed registration cannot open it.
 * Nothing in here changes data; filters arrive as request arguments and are validated by
 * ViewQuery before use.
 */
#[AsController]
final readonly class ControlCenterController
{
    /** Rows of the lists on the overview. */
    public const TOP_ROWS = 5;

    /** More rows than an analysis can produce: an export is never cut on its own. */
    private const EXPORT_ROWS = 1_000_000;

    public function __construct(
        private ControlCenter $center,
        private HealthInterface $health,
        private Presenter $presenter,
        private ModuleViewInterface $view,
        private LabelsInterface $labels,
        private CsvExporter $csv,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    public function overviewAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $query = new ViewQuery(Period::fromInput($this->input($request)['period'] ?? null));

        return $this->view->render(
            $request,
            'ControlCenter/Overview',
            $this->labels->get('title'),
            $this->presenter->overview(
                $query,
                $this->center->storage(),
                $this->health->report(),
                $this->center->totals(),
                $this->center->trend($query->period),
                $this->center->extensions($query, self::TOP_ROWS),
                $this->center->destinations($query, self::TOP_ROWS),
                $this->center->denials(new ViewQuery($query->period, sort: 'total'), self::TOP_ROWS),
            ),
        );
    }

    public function extensionsAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $query = ViewQuery::fromInput($this->input($request));

        return $this->list($request, $this->presenter->extensions($query, $this->center->storage(false), $this->center->extensions($query)));
    }

    public function destinationsAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $query = ViewQuery::fromInput($this->input($request));

        return $this->list(
            $request,
            $this->presenter->destinations($query, $this->center->storage(false), $this->center->destinations($query), $this->center->callerLabels($query->period)),
        );
    }

    public function denialsAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $query = ViewQuery::fromInput($this->input($request));

        return $this->list(
            $request,
            $this->presenter->denials($query, $this->center->storage(false), $this->center->denials($query), $this->center->callerLabels($query->period)),
        );
    }

    public function profilesAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $query = ViewQuery::fromInput($this->input($request));

        return $this->list(
            $request,
            $this->presenter->profiles($query, $this->center->storage(false), $this->center->profiles($query), $this->center->callerLabels($query->period)),
        );
    }

    /** Sends every row of a list view, with its filters and sorting, as a CSV file. */
    public function exportAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->administrator()) {
            return $this->refuse(403);
        }
        $input = $this->input($request);
        $view  = $input['view'] ?? null;
        $query = ViewQuery::fromInput($input)->withPage(1);
        $page  = match ($view) {
            LinksInterface::VIEW_EXTENSIONS   => $this->center->extensions($query, self::EXPORT_ROWS),
            LinksInterface::VIEW_DESTINATIONS => $this->center->destinations($query, self::EXPORT_ROWS),
            LinksInterface::VIEW_DENIALS      => $this->center->denials($query, self::EXPORT_ROWS),
            LinksInterface::VIEW_PROFILES     => $this->center->profiles($query, self::EXPORT_ROWS),
            default                           => null,
        };
        if (!$page instanceof ResultPage || !is_string($view)) {
            return $this->refuse(400);
        }
        $export = $this->presenter->export($view, $page);

        return $this->responses
            ->createResponse()
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="http-guard-' . $view . '-' . $query->period->value . ($page->truncated ? '-incomplete' : '') . '.csv"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream($this->csv->render($export['header'], $export['rows'])));
    }

    /** @param array<string,mixed> $variables */
    private function list(ServerRequestInterface $request, array $variables): ResponseInterface
    {
        return $this->view->render($request, 'ControlCenter/List', $this->labels->get('title'), $variables);
    }

    private function refuse(int $status): ResponseInterface
    {
        return $this->responses
            ->createResponse($status)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->streams->createStream($this->labels->get($status === 403 ? 'error.forbidden' : 'error.request')));
    }

    private function administrator(): bool
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication && $user->isAdmin();
    }

    /**
     * Request arguments; a submitted filter form takes precedence over the address.
     *
     * @return array<array-key,mixed>
     */
    private function input(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return (is_array($body) ? $body : []) + $request->getQueryParams();
    }
}
