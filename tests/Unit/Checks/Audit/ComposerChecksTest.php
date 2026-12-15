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

namespace Basilicom\PimcorePluginHealthCheck\Tests\Unit\Checks\Audit;

use Basilicom\PimcorePluginHealthCheck\Checks\Audit\AbstractComposerCheck;
use Basilicom\PimcorePluginHealthCheck\Checks\Audit\ComposerAuditCheck;
use Basilicom\PimcorePluginHealthCheck\Checks\Audit\ComposerOutdatedCheck;
use Basilicom\PimcorePluginHealthCheck\Checks\Report;
use Basilicom\PimcorePluginHealthCheck\Severity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ComposerChecksTest extends TestCase
{
    /** @var list<string> */
    private array $stubs = [];

    protected function tearDown(): void
    {
        foreach ($this->stubs as $stub) {
            @unlink($stub);
        }
    }

    #[Test]
    public function audit_isNotAvailableWhenComposerIsMissing(): void
    {
        // test
        $report = (new ComposerAuditCheck(true, '/nonexistent/composer', sys_get_temp_dir(), 5))->inspect();

        // verify
        $this->assertSame(Severity::NotAvailable, $report->severity);
        $this->assertStringStartsWith('n/a: ', $report->message);
    }

    #[Test]
    public function audit_isNotAvailableOnAnAuthenticationFailureAndShowsTheFirstStderrLine(): void
    {
        // prepare
        $binary = $this->stub('echo "Could not authenticate against repo.example.com" >&2; exit 1');

        // test
        $report = (new ComposerAuditCheck(true, $binary, sys_get_temp_dir(), 5))->inspect();

        // verify
        $this->assertSame(Severity::NotAvailable, $report->severity);
        $this->assertSame('n/a: Could not authenticate against repo.example.com', $report->message);
    }

    #[Test]
    public function audit_isNotAvailableOnATimeout(): void
    {
        // test
        $report = (new ComposerAuditCheck(true, $this->stub('sleep 5'), sys_get_temp_dir(), 1))->inspect();

        // verify
        $this->assertSame(Severity::NotAvailable, $report->severity);
        $this->assertSame('n/a: composer timed out after 1 s', $report->message);
    }

    #[Test]
    public function audit_isOkWithoutAdvisoriesAndFailsWithSome(): void
    {
        // prepare
        $clean = $this->stubJson('{"advisories":{},"abandoned":{}}');
        $dirty = $this->stubJson('{"advisories":{"acme/foo":[{"cve":"CVE-1"},{"cve":"CVE-2"}],"acme/bar":[{"cve":"CVE-3"}]}}', 2);

        // test
        $ok      = (new ComposerAuditCheck(true, $clean, sys_get_temp_dir(), 5))->inspect();
        $failure = (new ComposerAuditCheck(true, $dirty, sys_get_temp_dir(), 5))->inspect();

        // verify
        $this->assertSame(Severity::Ok, $ok->severity);
        $this->assertSame(Severity::Failure, $failure->severity);
        $this->assertSame(3, $failure->data['advisory_count']);
        $this->assertSame(['acme/foo', 'acme/bar'], $failure->data['packages']);
    }

    #[Test]
    public function outdated_countsDirectDependenciesAndGrades(): void
    {
        // prepare
        $binary = $this->stubJson('{"installed":[{"name":"a/b","version":"1.0"},{"name":"c/d","version":"2.0"}]}');

        // test
        $report = (new ComposerOutdatedCheck(true, $binary, sys_get_temp_dir(), 5, 1, 25))->inspect();

        // verify
        $this->assertSame(Severity::Warning, $report->severity);
        $this->assertSame('2 direct composer dependencies are outdated.', $report->message);
        $this->assertSame(['a/b', 'c/d'], $report->data['packages']);
    }

    #[Test]
    public function composer_runsWithoutPluginsScriptsOrTheInheritedEnvironment(): void
    {
        // prepare
        $binary = $this->stub("php -r 'echo json_encode([\"args\" => array_slice(\$argv, 1), \"env\" => getenv()]);' -- \"\$@\"");
        $check  = $this->probe($binary);
        putenv('HEALTH_CHECK_TEST_SECRET=from-getenv');
        $_ENV['HEALTH_CHECK_TEST_ENV']       = 'from-env';
        $_SERVER['HEALTH_CHECK_TEST_SERVER'] = 'from-server';

        try {
            // test
            [$output, $reason] = $check->call();
        } finally {
            putenv('HEALTH_CHECK_TEST_SECRET');
            unset($_ENV['HEALTH_CHECK_TEST_ENV'], $_SERVER['HEALTH_CHECK_TEST_SERVER']);
        }

        // verify
        $this->assertSame('', $reason);
        $this->assertSame(['audit', '--format=json', '--no-plugins', '--no-scripts', '--no-interaction'], $output['args']);
        $this->assertArrayHasKey('PATH', $output['env']);
        $this->assertSame('1', $output['env']['COMPOSER_NO_INTERACTION']);
        $this->assertArrayNotHasKey('HEALTH_CHECK_TEST_SECRET', $output['env']);
        $this->assertArrayNotHasKey('HEALTH_CHECK_TEST_ENV', $output['env']);
        $this->assertArrayNotHasKey('HEALTH_CHECK_TEST_SERVER', $output['env']);
    }

    #[Test]
    public function composer_passesHttpProxyOnOnlyOnTheCommandLine(): void
    {
        // prepare
        $check                 = $this->probe('/nonexistent/composer');
        $_SERVER['HTTP_PROXY'] = 'http://proxy.example:3128';

        try {
            // test
            $cli = $check->environmentFor('cli');
            $web = $check->environmentFor('fpm-fcgi');
        } finally {
            unset($_SERVER['HTTP_PROXY']);
        }

        // verify
        $this->assertArrayNotHasKey('HTTP_PROXY', $cli);
        $this->assertFalse($web['HTTP_PROXY']);
    }

    private function probe(string $binary): AbstractComposerCheck
    {
        return new readonly class (true, $binary, sys_get_temp_dir(), 5) extends AbstractComposerCheck {
            public function identifier(): string
            {
                return 'test:composer';
            }

            public function label(): string
            {
                return 'Composer';
            }

            /** @return array{0: array<string, mixed>|null, 1: string} */
            public function call(): array
            {
                return $this->composer(['audit', '--format=json']);
            }

            /** @return array<string, false> */
            public function environmentFor(string $sapi): array
            {
                return self::childEnvironment($sapi);
            }

            protected function examine(): Report
            {
                return Report::ok('');
            }
        };
    }

    private function stubJson(string $json, int $exitCode = 0): string
    {
        return $this->stub(sprintf("printf '%%s' %s; exit %d", escapeshellarg($json), $exitCode));
    }

    private function stub(string $body): string
    {
        $path = sys_get_temp_dir() . '/health-check-composer-' . bin2hex(random_bytes(6)) . '.sh';
        file_put_contents($path, "#!/bin/sh\n" . $body . "\n");
        chmod($path, 0o755);
        $this->stubs[] = $path;

        return $path;
    }
}
