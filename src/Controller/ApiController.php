<?php

declare(strict_types=1);

/**
 * This source file is available under the terms of the MIT License.
 * Full copyright and license information is available in
 * LICENSE.txt which is distributed with this source code.
 *
 * @copyright Copyright (c) Basilicom GmbH (https://basilicom.de)
 * @license   MIT
 */

namespace Basilicom\PimcorePluginHealthCheck\Controller;

use Basilicom\PimcorePluginHealthCheck\Audit\AuditRunner;
use Basilicom\PimcorePluginHealthCheck\Audit\StoredRun;
use Basilicom\PimcorePluginHealthCheck\Security\AccessGuard;
use Basilicom\PimcorePluginHealthCheck\Services\CheckResult;
use DateTimeInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The stored audit run as JSON, one entry per check, for monitoring tools that want the detail
 * the plain endpoint deliberately withholds. Authorised requests always answer 200 - the body
 * carries the verdict - except 404 for an unknown `?check=`, so a typo cannot look healthy.
 *
 * A missing run or one older than a day is computed during the request, so the API answers with
 * current data even where Pimcore's maintenance job does not run.
 */
final readonly class ApiController
{
    public function __construct(
        private AuditRunner $auditRunner,
        private AccessGuard $accessGuard,
        private bool $enabled,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[Route(
        path: '%pimcore_plugin_health_check.dashboard.api_path%',
        name: 'basilicom_health_check_api',
    )]
    public function apiAction(Request $request): Response
    {
        if (!$this->enabled) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        // the route accepts every method, so that any other than GET/HEAD gets the 404 of an unknown route
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true) || !$this->accessGuard->grantsApiAccess($request)) {
            $this->logger->notice('Health check API request rejected.');

            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $run = $this->auditRunner->refreshIfOlderThan(StoredRun::MAX_AGE_SECONDS, AuditRunner::CALLER_API);

        if ($run === null) {
            return $this->json(['status' => 'na', 'healthy' => null, 'generated_at' => null, 'summary' => null, 'checks' => [],
                'message'                => 'No audit run stored yet; the next attempt starts within the hour.']);
        }

        $identifier = $request->query->all()['check'] ?? null;
        $selection  = $run;

        // a monitor watching one check must not be set off by another, so the verdict covers the selection
        if (is_string($identifier) && $identifier !== '') {
            $result = $run->find($identifier);

            if ($result === null) {
                return $this->json(['error' => sprintf('Unknown check "%s"', $identifier)], Response::HTTP_NOT_FOUND);
            }

            $selection = new StoredRun($run->generatedAt, [$result], $run->durationMs);
        }

        return $this->json([
            'status'       => $selection->overall()->key(),
            'healthy'      => $selection->isHealthy(),
            'generated_at' => $run->generatedAt->format(DateTimeInterface::ATOM),
            'duration_ms'  => $run->durationMs,
            'summary'      => $selection->summary(),
            'checks'       => array_map(self::statusAndCounts(...), $selection->results),
        ]);
    }

    /**
     * Messages and the rest of the measured values name users, paths and versions; they stay on the
     * dashboard, which only admins open. Nested values go too, their keys are names as well.
     *
     * @return array<string, mixed>
     */
    private static function statusAndCounts(CheckResult $result): array
    {
        return [
            'identifier'  => $result->identifier(),
            'label'       => $result->label(),
            'status'      => $result->severity->key(),
            'data'        => array_filter($result->data, static fn (mixed $value): bool => is_int($value) || is_float($value)),
            'duration_ms' => $result->durationMs,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }
}
