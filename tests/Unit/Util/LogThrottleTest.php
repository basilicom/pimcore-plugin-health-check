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

namespace Basilicom\PimcorePluginHealthCheck\Tests\Unit\Util;

use Basilicom\PimcorePluginHealthCheck\Util\LogThrottle;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class LogThrottleTest extends TestCase
{
    #[Test]
    public function allows_letsEachKeyThroughOnceAnHour(): void
    {
        // prepare
        $throttle = new LogThrottle(new ArrayAdapter());

        // test / verify
        $this->assertTrue($throttle->allows('token_empty'));
        $this->assertFalse($throttle->allows('token_empty'));
        $this->assertTrue($throttle->allows('api_key_unusable'));
    }

    #[Test]
    public function allows_letsEverythingThroughWithoutAWorkingCache(): void
    {
        // prepare
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new RuntimeException('cache is down'));
        $throttle = new LogThrottle($cache);

        // test / verify
        $this->assertTrue($throttle->allows('token_empty'));
        $this->assertTrue($throttle->allows('token_empty'));
    }
}
