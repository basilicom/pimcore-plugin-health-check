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

use Basilicom\PimcorePluginHealthCheck\Audit\AuditRunner;
use Basilicom\PimcorePluginHealthCheck\Audit\RunStoreInterface;
use Basilicom\PimcorePluginHealthCheck\Audit\StoredRun;
use Basilicom\PimcorePluginHealthCheck\Checks\Report;
use Basilicom\PimcorePluginHealthCheck\Services\HealthCheckService;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\Checks\ReportingFixtureCheck;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\Checks\SpyCheck;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\InMemoryRunStore;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class AuditRunnerTest extends TestCase
{
    #[Test]
    public function refreshIfOlderThan_returnsAFreshRunWithoutRunningAnyCheck(): void
    {
        // prepare
        $spy    = new SpyCheck();
        $stored = new StoredRun(new DateTimeImmutable('-10 minutes'), []);
        $runner = $this->runner(new InMemoryRunStore($stored), $spy);

        // test
        $run = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);

        // verify
        $this->assertSame($stored, $run);
        $this->assertFalse($spy->wasCalled());
    }

    #[Test]
    public function refreshIfOlderThan_runsAndStoresAStaleRun(): void
    {
        // prepare
        $spy    = new SpyCheck();
        $stale  = new StoredRun(new DateTimeImmutable('-2 hours'), []);
        $store  = new InMemoryRunStore($stale);
        $runner = $this->runner($store, $spy);

        // test
        $run = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);

        // verify
        $this->assertTrue($spy->wasCalled());
        $this->assertNotSame($stale, $run);
        $this->assertSame($run, $store->load());
        $this->assertGreaterThan($stale->generatedAt, $run?->generatedAt);
    }

    #[Test]
    public function refreshIfOlderThan_runsAndStoresAMissingRun(): void
    {
        // prepare
        $store  = new InMemoryRunStore();
        $runner = $this->runner($store, new SpyCheck());

        // test
        $run = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);

        // verify
        $this->assertNotNull($run);
        $this->assertSame($run, $store->load());
    }

    #[Test]
    public function refreshIfOlderThan_returnsTheStoredRunWhileAnotherRunIsInProgress(): void
    {
        // prepare
        $locks = new LockFactory(new InMemoryStore());
        $held  = $locks->createLock(AuditRunner::RUN_LOCK_KEY);
        $this->assertTrue($held->acquire());
        $spy    = new SpyCheck();
        $stale  = new StoredRun(new DateTimeImmutable('-2 hours'), []);
        $runner = $this->runner(new InMemoryRunStore($stale), $spy, $locks);

        // test
        $run     = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);
        $missing = $this->runner(new InMemoryRunStore(), $spy, $locks)->refreshIfOlderThan(3600, AuditRunner::CALLER_MAINTENANCE);

        // verify
        $this->assertSame($stale, $run);
        $this->assertNull($missing);
        $this->assertFalse($spy->wasCalled());
    }

    #[Test]
    public function refreshIfOlderThan_doesNotSpendAnAttemptWhileAnotherRunIsInProgress(): void
    {
        // prepare
        $calls  = 0;
        $locks  = new LockFactory(new InMemoryStore());
        $held   = $locks->createLock(AuditRunner::RUN_LOCK_KEY, null, false);
        $runner = $this->countingRunner(new InMemoryRunStore(), $calls, $locks);
        $this->assertTrue($held->acquire());

        // test
        $during = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);
        $held->release();
        $after = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);

        // verify
        $this->assertNull($during);
        $this->assertNotNull($after);
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function refreshIfOlderThan_letsMaintenanceRunOnceTheRunLockOfAnAbortedApiRunHasExpired(): void
    {
        // prepare: an API run cut short by a time limit leaves both of its locks behind
        $calls   = 0;
        $locks   = new LockFactory(new InMemoryStore());
        $runLock = $locks->createLock(AuditRunner::RUN_LOCK_KEY, null, false);
        $attempt = $locks->createLock(AuditRunner::ATTEMPT_LOCK_KEY_PREFIX . AuditRunner::CALLER_API, null, false);
        $this->assertTrue($runLock->acquire());
        $this->assertTrue($attempt->acquire());
        $runner = $this->countingRunner(new InMemoryRunStore(), $calls, $locks);

        // test
        $whileHeld = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_MAINTENANCE);
        $runLock->release();
        $maintenance = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_MAINTENANCE);

        // verify
        $this->assertNull($whileHeld);
        $this->assertNotNull($maintenance);
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function refreshIfOlderThan_returnsTheStoredRunWhileThisCallersAttemptIsSpent(): void
    {
        // prepare
        $spy     = new SpyCheck();
        $locks   = new LockFactory(new InMemoryStore());
        $attempt = $locks->createLock(AuditRunner::ATTEMPT_LOCK_KEY_PREFIX . AuditRunner::CALLER_API, null, false);
        $this->assertTrue($attempt->acquire());
        $stale = new StoredRun(new DateTimeImmutable('-2 days'), []);

        // test
        $run = $this->runner(new InMemoryRunStore($stale), $spy, $locks)->refreshIfOlderThan(3600, AuditRunner::CALLER_API);

        // verify
        $this->assertSame($stale, $run);
        $this->assertFalse($spy->wasCalled());
    }

    #[Test]
    public function refreshIfOlderThan_triesAgainNoSoonerThanAnHourPerCallerAfterAFailedSave(): void
    {
        // prepare
        $calls   = 0;
        $dropped = new class () implements RunStoreInterface {
            public function save(StoredRun $run): void
            {
            }

            public function load(): ?StoredRun
            {
                return null;
            }
        };
        $runner = $this->countingRunner($dropped, $calls, new LockFactory(new InMemoryStore()));

        // test
        $api              = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);
        $apiAgain         = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);
        $maintenance      = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_MAINTENANCE);
        $maintenanceAgain = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_MAINTENANCE);

        // verify
        $this->assertNotNull($api);
        $this->assertNull($apiAgain);
        $this->assertNotNull($maintenance);
        $this->assertNull($maintenanceAgain);
        $this->assertSame(2, $calls);
    }

    #[Test]
    public function refreshIfOlderThan_releasesTheRunLockAfterAnExceptionButKeepsTheAttempt(): void
    {
        // prepare
        $calls  = 0;
        $locks  = new LockFactory(new InMemoryStore());
        $broken = new class () implements RunStoreInterface {
            public function save(StoredRun $run): void
            {
                throw new RuntimeException('database is gone');
            }

            public function load(): ?StoredRun
            {
                return null;
            }
        };
        $runner = $this->countingRunner($broken, $calls, $locks);

        // test
        try {
            $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException) {
        }
        $again = $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_API);

        // verify
        $this->assertNull($again);
        $this->assertSame(1, $calls);
        $this->assertTrue($locks->createLock(AuditRunner::RUN_LOCK_KEY)->acquire());
    }

    #[Test]
    public function refreshIfOlderThan_holdsTheRunLockWhileRunningAndReleasesItAfterwards(): void
    {
        // prepare
        $locks         = new LockFactory(new InMemoryStore());
        $freeMeanwhile = null;
        $probe         = new ReportingFixtureCheck(static function () use ($locks, &$freeMeanwhile): Report {
            $freeMeanwhile = $locks->createLock(AuditRunner::RUN_LOCK_KEY)->acquire();

            return Report::ok('');
        });
        $runner = new AuditRunner(new HealthCheckService([$probe], 5000), new HealthCheckService([], 5000), new InMemoryRunStore(), $locks, 120000);

        // test
        $runner->refreshIfOlderThan(3600, AuditRunner::CALLER_MAINTENANCE);

        // verify
        $this->assertFalse($freeMeanwhile);
        $this->assertTrue($locks->createLock(AuditRunner::RUN_LOCK_KEY)->acquire());
    }

    #[Test]
    public function run_runsCoreAndAuditChecksWithoutStoring(): void
    {
        // prepare
        $core   = new SpyCheck();
        $audit  = new SpyCheck();
        $store  = new InMemoryRunStore();
        $runner = new AuditRunner(new HealthCheckService([$core], 5000), new HealthCheckService([$audit], 5000), $store, new LockFactory(new InMemoryStore()), 120000);

        // test
        $run = $runner->run();

        // verify
        $this->assertCount(2, $run->results);
        $this->assertTrue($core->wasCalled());
        $this->assertTrue($audit->wasCalled());
        $this->assertNull($store->load());
    }

    private function countingRunner(RunStoreInterface $store, int &$calls, LockFactory $locks): AuditRunner
    {
        $counting = new ReportingFixtureCheck(static function () use (&$calls): Report {
            ++$calls;

            return Report::ok('');
        });

        return new AuditRunner(new HealthCheckService([$counting], 5000), new HealthCheckService([], 5000), $store, $locks, 120000);
    }

    private function runner(InMemoryRunStore $store, SpyCheck $spy, ?LockFactory $locks = null): AuditRunner
    {
        return new AuditRunner(
            new HealthCheckService([$spy], 5000),
            new HealthCheckService([], 5000),
            $store,
            $locks ?? new LockFactory(new InMemoryStore()),
            120000,
        );
    }
}
