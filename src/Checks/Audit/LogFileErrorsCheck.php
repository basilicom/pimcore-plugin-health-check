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

namespace Basilicom\PimcorePluginHealthCheck\Checks\Audit;

use Basilicom\PimcorePluginHealthCheck\Checks\AbstractReportingCheck;
use Basilicom\PimcorePluginHealthCheck\Checks\Report;
use DateTimeImmutable;
use Throwable;

final readonly class LogFileErrorsCheck extends AbstractReportingCheck
{
    /** @param list<string> $files file names relative to the log directory */
    public function __construct(
        bool $enabled,
        private string $logDirectory,
        private array $files,
        private int $lookbackHours,
        private int|float|null $warningThreshold,
        private int|float|null $failureThreshold,
        private int $maxBytes,
    ) {
        parent::__construct($enabled);
    }

    public function identifier(): string
    {
        return 'logs:log_file_errors';
    }

    public function label(): string
    {
        return 'Log File Errors';
    }

    protected function examine(): Report
    {
        // without the execute bit a directory lists its files but every one of them looks missing
        if (!is_dir($this->logDirectory) || !is_readable($this->logDirectory) || !is_executable($this->logDirectory)) {
            return Report::notAvailable('The log directory is missing or not readable.');
        }

        $total      = 0;
        $details    = [];
        $read       = false;
        $unreadable = false;

        foreach ($this->files as $file) {
            $path = rtrim($this->logDirectory, '/') . '/' . ltrim($file, '/');

            // Monolog creates a log file with its first entry, and Pimcore's maintenance renames
            // it daily: a missing file usually means no error since then
            if (!file_exists($path) && !is_link($path)) {
                $details[$file] = 'not written yet';

                continue;
            }

            // a link to a stream such as stderr, or one that points nowhere, cannot be counted
            if (!is_file($path)) {
                $details[$file] = 'not a regular file';
                $unreadable     = true;

                continue;
            }

            if (!is_readable($path)) {
                $details[$file] = 'not readable';
                $unreadable     = true;

                continue;
            }

            $read           = true;
            $count          = $this->countRecentErrors($path);
            $details[$file] = $count;
            $total += $count;
        }

        $data = ['total_errors' => $total, 'lookback_hours' => $this->lookbackHours, 'files' => $details];

        if (!$read) {
            return $unreadable
                ? Report::notAvailable('The configured log files cannot be read.', ['files' => $details])
                : Report::ok('No error log written yet.', $data);
        }

        return Report::graded(
            $total,
            $this->warningThreshold,
            $this->failureThreshold,
            sprintf('Found %d errors in log files in the last %d hours.', $total, $this->lookbackHours),
            $data
        );
    }

    /** Only the tail of a large file is scanned, so the check stays cheap on a busy log. */
    private function countRecentErrors(string $path): int
    {
        $cutoff = new DateTimeImmutable(sprintf('-%d hours', $this->lookbackHours));
        $handle = @fopen($path, 'r');
        $count  = 0;

        if ($handle === false) {
            return 0;
        }

        try {
            if ($this->maxBytes > 0 && (int)filesize($path) > $this->maxBytes) {
                fseek($handle, -$this->maxBytes, SEEK_END);
                fgets($handle); // discard the partial line the seek landed in
            }

            while (($line = fgets($handle)) !== false) {
                // Monolog writes [2026-11-23T10:00:00.000000+00:00], PHP's own error log [23-Nov-2026 10:00:00 UTC]
                if (preg_match('/\[(\d{4}-\d{2}-\d{2}[\sT]\d{2}:\d{2}:\d{2}|\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}(?: [^\]]+)?)/', $line, $matches) !== 1) {
                    continue;
                }

                try {
                    if (new DateTimeImmutable($matches[1]) < $cutoff) {
                        continue;
                    }
                } catch (Throwable) {
                    continue;
                }

                if (preg_match('/\.(ERROR|CRITICAL|ALERT|EMERGENCY)\b/i', $line) === 1
                    || preg_match('/\b(Fatal error|Parse error|PHP Fatal|PHP Warning|PHP Error)\b/i', $line) === 1
                ) {
                    ++$count;
                }
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }
}
