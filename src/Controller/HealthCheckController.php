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

use Basilicom\PimcorePluginHealthCheck\Security\SharedSecret;
use Basilicom\PimcorePluginHealthCheck\Services\CheckResult;
use Basilicom\PimcorePluginHealthCheck\Services\HealthCheckService;
use Basilicom\PimcorePluginHealthCheck\Util\LogThrottle;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

final readonly class HealthCheckController
{
    private const string TOKEN_HEADER = 'X-Health-Check-Token';

    public function __construct(
        private HealthCheckService $healthCheckService,
        private LoggerInterface $logger,
        private ?string $token = null,
        private LogThrottle $logThrottle = new LogThrottle(new ArrayAdapter()),
    ) {
    }

    #[Route(
        path: '/health-check-status', // naming to not collide with other routes
        name: 'health_check_status',
    )]
    public function checkAction(Request $request): Response
    {
        if (!self::isRead($request)) {
            return $this->reject('method not allowed');
        }

        // before any check runs, so an anonymous caller cannot make the server do the work
        if (!$this->isAuthorised($request)) {
            return $this->reject('missing or wrong token');
        }

        // ties this response to its log entries, which hold the actual reason
        $id = bin2hex(random_bytes(8));

        try {
            $results = $this->healthCheckService->run();
        } catch (Throwable $exception) {
            $this->logger->error(sprintf('Health check could not run [%s]', $id), ['exception' => $exception]);

            return $this->plainText(sprintf('FAILURE: [%s]', $id), Response::HTTP_SERVICE_UNAVAILABLE);
        }

        foreach ($results as $result) {
            if ($result->hasFailed()) {
                $this->logger->error(
                    sprintf('Health check "%s" failed [%s]: %s', $result->shortName(), $id, $result->reason()),
                    ['exception' => $result->failure]
                );
            } elseif ($result->isWarning()) {
                $this->logger->warning(
                    sprintf('Health check "%s" warned [%s]: %s', $result->shortName(), $id, $result->reason()),
                    ['exception' => $result->failure]
                );
            }
        }

        // a warning means degraded, not broken - it must never take the node out of the load balancer
        if (array_filter($results, static fn (CheckResult $result): bool => $result->hasFailed()) === []) {
            return $this->plainText('SUCCESS', Response::HTTP_OK);
        }

        // the token is optional, so the body must stay safe for an anonymous caller either way
        return $this->plainText(sprintf('FAILURE: [%s]', $id), Response::HTTP_SERVICE_UNAVAILABLE);
    }

    /**
     * Readiness answers "should this node get traffic". Liveness answers "should this process be
     * restarted", and no external dependency can be fixed by a restart - so this deliberately runs
     * no check. Reaching it already proves the process is up, PHP responds and the kernel routed.
     */
    #[Route(
        path: '/health-check-live',
        name: 'health_check_live',
    )]
    public function liveAction(Request $request): Response
    {
        if (!self::isRead($request)) {
            return $this->reject('method not allowed');
        }

        if (!$this->isAuthorised($request)) {
            return $this->reject('missing or wrong token');
        }

        return $this->plainText('SUCCESS', Response::HTTP_OK);
    }

    private function reject(string $reason): Response
    {
        $this->logger->notice(sprintf('Health check request rejected: %s.', $reason));

        // a 404 is indistinguishable from an unknown route, a 401 or a 405 would confirm the endpoint
        return $this->plainText('', Response::HTTP_NOT_FOUND);
    }

    private static function isRead(Request $request): bool
    {
        return in_array($request->getMethod(), ['GET', 'HEAD'], true);
    }

    private function isAuthorised(Request $request): bool
    {
        if ($this->token === null) {
            return true;
        }

        if (SharedSecret::isBlank($this->token)) {
            if ($this->logThrottle->allows('token_empty')) {
                $this->logger->error('The health check token is configured but empty; the endpoint answers 404 to every request.');
            }

            return false;
        }

        // a short token still opens the endpoint: refusing it would take the node out of the load balancer
        if (SharedSecret::isTooShort($this->token) && $this->logThrottle->allows('token_short')) {
            $this->logger->error(sprintf('The health check token is shorter than %d characters.', SharedSecret::MIN_LENGTH));
        }

        // query->get() throws BadRequestException on ?token[]=x, which the kernel turns into a 400
        // and would confirm the route exists; all() returns the raw value and never throws
        $presented = $request->headers->get(self::TOKEN_HEADER) ?? $request->query->all()['token'] ?? null;

        return is_string($presented) && hash_equals(trim($this->token), $presented);
    }

    private function plainText(string $body, int $status): Response
    {
        $response = new Response($body, $status);
        $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }
}
