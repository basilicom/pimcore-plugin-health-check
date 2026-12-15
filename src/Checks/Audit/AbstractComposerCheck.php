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
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Composer is not guaranteed to be installed, reachable or authorised on a production host, so
 * every failure mode ends up as NotAvailable, never as a failure.
 */
abstract readonly class AbstractComposerCheck extends AbstractReportingCheck
{
    /**
     * What composer needs to find PHP, its configuration, its credentials and the network. Every other
     * variable of the PHP process - application secrets among them - stays out of the child process.
     */
    private const array INHERITED_ENVIRONMENT = [
        'PATH', 'HOME', 'TMPDIR',
        'COMPOSER_HOME', 'COMPOSER_CACHE_DIR', 'COMPOSER_AUTH',
        'HTTP_PROXY', 'http_proxy', 'HTTPS_PROXY', 'https_proxy', 'NO_PROXY', 'no_proxy',
        'SSL_CERT_FILE', 'SSL_CERT_DIR',
        'PHPRC', 'PHP_INI_SCAN_DIR',
        'XDG_CONFIG_HOME', 'XDG_CACHE_HOME',
    ];

    public function __construct(
        bool $enabled,
        private string $binary,
        private string $workingDirectory,
        private int $timeoutSeconds,
    ) {
        parent::__construct($enabled);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: array<string, mixed>|null, 1: string} decoded JSON, or null plus a short reason
     */
    protected function composer(array $arguments): array
    {
        try {
            // plugins and scripts are project code; an inventory check runs neither
            $process = new Process(
                [$this->binary, ...$arguments, '--no-plugins', '--no-scripts', '--no-interaction'],
                $this->workingDirectory,
                ['COMPOSER_NO_INTERACTION' => '1'] + self::childEnvironment(PHP_SAPI),
                null,
                (float)$this->timeoutSeconds
            );
            $process->run();
        } catch (ProcessTimedOutException) {
            return [null, sprintf('composer timed out after %d s', $this->timeoutSeconds)];
        } catch (Throwable $exception) {
            return [null, (new \ReflectionClass($exception))->getShortName()];
        }

        $decoded = json_decode(trim($process->getOutput()), true);

        if (!is_array($decoded)) {
            return [null, self::firstLine($process->getErrorOutput()) ?? 'composer returned no JSON'];
        }

        return [$decoded, ''];
    }

    /**
     * Process passes on the environment of the PHP process and drops a variable set to false. Outside
     * the CLI, HTTP_PROXY comes from the request, not from the host, so it is dropped there as well.
     *
     * @return array<string, false>
     */
    protected static function childEnvironment(string $sapi): array
    {
        $inherited = array_keys(getenv() + $_ENV + array_filter($_SERVER, 'is_string'));
        $kept      = $sapi === 'cli' ? self::INHERITED_ENVIRONMENT : array_diff(self::INHERITED_ENVIRONMENT, ['HTTP_PROXY']);

        return array_fill_keys(array_diff($inherited, $kept), false);
    }

    private static function firstLine(string $output): ?string
    {
        $line = strtok(trim($output), "\n");

        return is_string($line) && trim($line) !== '' ? mb_substr(trim($line), 0, 160) : null;
    }
}
