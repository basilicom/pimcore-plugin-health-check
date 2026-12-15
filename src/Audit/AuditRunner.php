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

namespace Basilicom\PimcorePluginHealthCheck\Audit;

use Basilicom\PimcorePluginHealthCheck\Services\HealthCheckService;
use DateTimeImmutable;
use Symfony\Component\Lock\LockFactory;

/**
 * Runs the core and the audit checks as one audit run. The console command, the maintenance task
 * and the API all go through here.
 */
final readonly class AuditRunner
{
    public const string CALLER_API         = 'api';
    public const string CALLER_MAINTENANCE = 'maintenance';

    public const string RUN_LOCK_KEY            = 'basilicom_health_check_audit';
    public const string ATTEMPT_LOCK_KEY_PREFIX = 'basilicom_health_check_audit_attempt_';

    private const int ATTEMPT_INTERVAL_SECONDS = 3600;

    // a check already running when the budget runs out still finishes, composer for up to its own timeout
    private const int LOCK_MARGIN_SECONDS = 300;

    public function __construct(
        private HealthCheckService $coreService,
        private HealthCheckService $auditService,
        private RunStoreInterface $runStore,
        private LockFactory $lockFactory,
        private int $auditTimeoutMilliseconds,
    ) {
    }

    /** Runs every active check without storing the result. */
    public function run(): StoredRun
    {
        $start   = hrtime(true);
        $results = [...$this->coreService->run(), ...$this->auditService->run()];

        return new StoredRun(new DateTimeImmutable(), $results, intdiv(hrtime(true) - $start, 1_000_000));
    }

    /** Runs every active check and stores the result for the dashboard and the API. */
    public function runAndStore(): StoredRun
    {
        $run = $this->run();
        $this->runStore->save($run);

        return $run;
    }

    /**
     * The stored run while it is younger than the given age, otherwise a new, stored one. Returns
     * what is stored - null if nothing is - without waiting while another run is in progress, and
     * when this caller has already made an attempt within the hour.
     *
     * Two locks: the run lock keeps runs apart and is released afterwards; if the process dies it
     * expires with the audit budget. The attempt lock of each caller is never released but expires
     * after an hour, so an attempt that fails to store its run or that a time limit of the web server
     * cuts short is not repeated on every request. Each caller has its own, so API requests cut short
     * again and again cannot keep the maintenance task from running.
     *
     * @param self::CALLER_* $caller
     */
    public function refreshIfOlderThan(int $maxAgeSeconds, string $caller): ?StoredRun
    {
        $stored = $this->runStore->load();

        if ($stored !== null && !$stored->isOlderThan($maxAgeSeconds)) {
            return $stored;
        }

        $runLock = $this->lockFactory->createLock(self::RUN_LOCK_KEY, $this->auditTimeoutMilliseconds / 1000 + self::LOCK_MARGIN_SECONDS, false);

        if (!$runLock->acquire()) {
            return $stored;
        }

        try {
            $attempt = $this->lockFactory->createLock(self::ATTEMPT_LOCK_KEY_PREFIX . $caller, self::ATTEMPT_INTERVAL_SECONDS, false);

            if (!$attempt->acquire()) {
                return $stored;
            }

            return $this->runAndStore();
        } finally {
            $runLock->release();
        }
    }
}
