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

namespace Basilicom\PimcorePluginHealthCheck\Security;

use Basilicom\PimcorePluginHealthCheck\Util\LogThrottle;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

/**
 * Gate for the dashboard and the JSON API. Both show what the monitoring endpoint hides. The
 * dashboard, with every message and measured value, opens to a logged in Pimcore admin only; the
 * API, which carries statuses and counts, also to a caller presenting the API key.
 *
 * The key is a separate secret from the monitoring token on purpose: the token only answers
 * "healthy or not", the key hands out the state of every check. It travels in a header, never in
 * the query string - query strings end up in access logs, proxy logs and browser history.
 */
final readonly class AccessGuard
{
    public const string API_KEY_HEADER = 'X-Health-Check-Api-Key';

    public function __construct(
        private AdminSessionInterface $adminSession,
        private ?string $apiKey = null,
        private LoggerInterface $logger = new NullLogger(),
        private LogThrottle $logThrottle = new LogThrottle(new ArrayAdapter()),
    ) {
    }

    /** A logged in admin only; the API key does not open the dashboard. */
    public function grantsDashboardAccess(Request $request): bool
    {
        return $this->adminSession->isAdmin($request);
    }

    /** The API key in its header, or a logged in admin. */
    public function grantsApiAccess(Request $request): bool
    {
        // cheap and constant-time first, so an anonymous caller never costs a session lookup
        if ($this->apiKey !== null) {
            $presented = $request->headers->get(self::API_KEY_HEADER);

            if (is_string($presented) && $this->acceptsApiKey($presented)) {
                return true;
            }
        }

        return $this->adminSession->isAdmin($request);
    }

    private function acceptsApiKey(string $presented): bool
    {
        $apiKey = (string)$this->apiKey;

        if (SharedSecret::isTooShort($apiKey)) {
            if ($this->logThrottle->allows('api_key_unusable')) {
                $this->logger->error(sprintf(
                    'The health check API key is configured but empty or shorter than %d characters; the key grants no access.',
                    SharedSecret::MIN_LENGTH
                ));
            }

            return false;
        }

        return hash_equals(trim($apiKey), $presented);
    }
}
