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

namespace Basilicom\PimcorePluginHealthCheck\Tests\Unit\Audit;

use Basilicom\PimcorePluginHealthCheck\Audit\AuditMaintenanceTask;
use Basilicom\PimcorePluginHealthCheck\Audit\AuditRunner;
use Basilicom\PimcorePluginHealthCheck\Audit\StoredRun;
use Basilicom\PimcorePluginHealthCheck\Services\HealthCheckService;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\Checks\SpyCheck;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\InMemoryRunStore;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class AuditMaintenanceTaskTest extends TestCase
{
    #[Test]
    public function execute_refreshesARunOlderThanAnHour(): void
    {
        // prepare
        $spy = new SpyCheck();

        // test
        $this->task(new InMemoryRunStore(new StoredRun(new DateTimeImmutable('-61 minutes'), [])), $spy, true)->execute();

        // verify
        $this->assertTrue($spy->wasCalled());
    }

    #[Test]
    public function execute_leavesARunYoungerThanAnHour(): void
    {
        // prepare
        $spy = new SpyCheck();

        // test
        $this->task(new InMemoryRunStore(new StoredRun(new DateTimeImmutable('-59 minutes'), [])), $spy, true)->execute();

        // verify
        $this->assertFalse($spy->wasCalled());
    }

    #[Test]
    public function execute_doesNothingWhileTheDashboardIsDisabled(): void
    {
        // prepare
        $spy   = new SpyCheck();
        $store = new InMemoryRunStore();

        // test
        $this->task($store, $spy, false)->execute();

        // verify
        $this->assertFalse($spy->wasCalled());
        $this->assertNull($store->load());
    }

    #[Test]
    public function execute_spendsTheAttemptOfTheMaintenanceTaskNotTheOneOfTheApi(): void
    {
        // prepare
        $spy    = new SpyCheck();
        $locks  = new LockFactory(new InMemoryStore());
        $apiTry = $locks->createLock(AuditRunner::ATTEMPT_LOCK_KEY_PREFIX . AuditRunner::CALLER_API, null, false);
        $this->assertTrue($apiTry->acquire());
        $runner = new AuditRunner(new HealthCheckService([$spy], 5000), new HealthCheckService([], 5000), new InMemoryRunStore(), $locks, 120000);

        // test
        (new AuditMaintenanceTask($runner, true))->execute();

        // verify
        $this->assertTrue($spy->wasCalled());
        $this->assertFalse($locks->createLock(AuditRunner::ATTEMPT_LOCK_KEY_PREFIX . AuditRunner::CALLER_MAINTENANCE)->acquire());
    }

    private function task(InMemoryRunStore $store, SpyCheck $spy, bool $enabled): AuditMaintenanceTask
    {
        $runner = new AuditRunner(new HealthCheckService([$spy], 5000), new HealthCheckService([], 5000), $store, new LockFactory(new InMemoryStore()), 120000);

        return new AuditMaintenanceTask($runner, $enabled);
    }
}
