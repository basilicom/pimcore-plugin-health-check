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

use Pimcore\Maintenance\TaskInterface;

/**
 * Keeps the stored audit run current without a cron job of its own. Pimcore's maintenance job
 * starts it on every cycle, usually every five minutes; it runs the audit at most once an hour.
 */
final readonly class AuditMaintenanceTask implements TaskInterface
{
    public const int INTERVAL_SECONDS = 3600;

    public function __construct(
        private AuditRunner $auditRunner,
        private bool $enabled,
    ) {
    }

    public function execute(): void
    {
        // the run is read by the dashboard and the API only
        if (!$this->enabled) {
            return;
        }

        $this->auditRunner->refreshIfOlderThan(self::INTERVAL_SECONDS, AuditRunner::CALLER_MAINTENANCE);
    }
}
