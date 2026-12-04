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

namespace Basilicom\PimcorePluginHealthCheck\Util;

use Psr\Cache\CacheItemPoolInterface;
use Throwable;

/**
 * Lets a log message that every request would repeat through once an hour per key. A
 * misconfiguration is reported, but a monitor polling every minute does not fill the error log -
 * which `log_file_errors` counts.
 */
final readonly class LogThrottle
{
    private const int INTERVAL_SECONDS = 3600;

    public function __construct(private CacheItemPoolInterface $cache)
    {
    }

    /** True for the first call per key within the interval; true as well when the cache fails. */
    public function allows(string $key): bool
    {
        try {
            $item = $this->cache->getItem('basilicom_health_check.log.' . $key);

            if ($item->isHit()) {
                return false;
            }

            $this->cache->save($item->set(true)->expiresAfter(self::INTERVAL_SECONDS));
        } catch (Throwable) {
            // without a working cache every occurrence is logged, rather than none
        }

        return true;
    }
}
