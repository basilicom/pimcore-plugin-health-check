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

namespace Basilicom\PimcorePluginHealthCheck\Tests\Unit\Controller;

use Basilicom\PimcorePluginHealthCheck\Audit\AuditRunner;
use Basilicom\PimcorePluginHealthCheck\Audit\StoredRun;
use Basilicom\PimcorePluginHealthCheck\Controller\ApiController;
use Basilicom\PimcorePluginHealthCheck\Security\AccessGuard;
use Basilicom\PimcorePluginHealthCheck\Security\AdminSessionInterface;
use Basilicom\PimcorePluginHealthCheck\Services\CheckResult;
use Basilicom\PimcorePluginHealthCheck\Services\HealthCheckService;
use Basilicom\PimcorePluginHealthCheck\Severity;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\Checks\SpyCheck;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\InMemoryRunStore;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class ApiControllerTest extends TestCase
{
    private const string KEY = 'a-valid-api-key-of-16-chars-or-more';

    #[Test]
    public function apiAction_answersAnEmpty404WhenDisabledOrUnauthorised(): void
    {
        // test
        $disabled     = ($this->api(new InMemoryRunStore(), $this->guard(true), false))->apiAction(new Request());
        $unauthorised = ($this->api(new InMemoryRunStore(), $this->guard(false), true))->apiAction(new Request());

        // verify
        $this->assertSame(404, $disabled->getStatusCode());
        $this->assertSame('', $disabled->getContent());
        $this->assertSame(404, $unauthorised->getStatusCode());
    }

    #[Test]
    public function apiAction_acceptsTheApiKeyHeader(): void
    {
        // prepare
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, self::KEY);

        // test
        $response = ($this->api(new InMemoryRunStore($this->storedRun()), $this->guard(false), true))->apiAction($request);

        // verify
        $this->assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function apiAction_returnsTheDocumentedPayload(): void
    {
        // test
        $run      = $this->storedRun();
        $response = ($this->api(new InMemoryRunStore($run), $this->guard(true), true))->apiAction(new Request());
        $payload  = json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // verify
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('critical', $payload['status']);
        $this->assertFalse($payload['healthy']);
        $this->assertSame($run->generatedAt->format(DATE_ATOM), $payload['generated_at']);
        $this->assertSame(['ok' => 1, 'warning' => 0, 'critical' => 1, 'skipped' => 0, 'na' => 0], $payload['summary']);
        $this->assertCount(2, $payload['checks']);
        $this->assertSame([
            'identifier'  => 'logs:application_log_errors',
            'label'       => 'Application Log Errors',
            'status'      => 'critical',
            'data'        => ['error_count' => 2379, 'lookback_hours' => 24],
            'duration_ms' => 12,
        ], $payload['checks'][0]);
    }

    #[Test]
    public function apiAction_returnsStatusAndCountsOnly(): void
    {
        // prepare
        $run = new StoredRun(new DateTimeImmutable('-1 hour'), [
            new CheckResult('App\\Health\\UsersCheck', Severity::Warning, null, '2 admin users have no two factor authentication configured: alice, bob', [
                'count'    => 2,
                'ratio'    => 0.5,
                'names'    => ['alice', 'bob'],
                'version'  => '10.11.6-MariaDB',
                'path'     => '/var/www/html/templates',
                'by_queue' => ['failed' => 1],
                'debug'    => true,
            ], 'security:users_without_2fa', 'Users Without 2FA', 3),
        ]);

        // test
        $response = $this->api(new InMemoryRunStore($run), $this->guard(true), true)->apiAction(new Request());
        $payload  = json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // verify
        $this->assertSame([
            'identifier'  => 'security:users_without_2fa',
            'label'       => 'Users Without 2FA',
            'status'      => 'warning',
            'data'        => ['count' => 2, 'ratio' => 0.5],
            'duration_ms' => 3,
        ], $payload['checks'][0]);
        $this->assertStringNotContainsString('alice', (string)$response->getContent());
    }

    #[Test]
    public function apiAction_gradesASelectedCheckOnItsOwn(): void
    {
        // test
        $response = $this->api(new InMemoryRunStore($this->storedRun()), $this->guard(true), true)->apiAction(new Request(['check' => 'core:database_accessible']));
        $payload  = json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // verify
        $this->assertSame('ok', $payload['status']);
        $this->assertTrue($payload['healthy']);
        $this->assertSame(['ok' => 1, 'warning' => 0, 'critical' => 0, 'skipped' => 0, 'na' => 0], $payload['summary']);
    }

    #[Test]
    public function apiAction_filtersToOneCheckAnd404sAnUnknownIdentifier(): void
    {
        // test
        $one     = ($this->api(new InMemoryRunStore($this->storedRun()), $this->guard(true), true))->apiAction(new Request(['check' => 'core:database_accessible']));
        $unknown = ($this->api(new InMemoryRunStore($this->storedRun()), $this->guard(true), true))->apiAction(new Request(['check' => 'nope:nothing']));

        // verify
        $payload = json_decode((string)$one->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $payload['checks']);
        $this->assertSame('core:database_accessible', $payload['checks'][0]['identifier']);
        $this->assertSame(404, $unknown->getStatusCode());
        $this->assertStringContainsString('Unknown check', (string)$unknown->getContent());
    }

    #[Test]
    public function apiAction_generatesARunWhenNoneIsStored(): void
    {
        // prepare
        $spy   = new SpyCheck();
        $store = new InMemoryRunStore();

        // test
        $response = $this->api($store, $this->guard(true), true, spy: $spy)->apiAction(new Request());
        $payload  = json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // verify
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($spy->wasCalled());
        $this->assertNotNull($store->load());
        $this->assertSame('ok', $payload['status']);
    }

    #[Test]
    public function apiAction_regeneratesARunOlderThanADay(): void
    {
        // prepare
        $spy   = new SpyCheck();
        $stale = new StoredRun(new DateTimeImmutable('-25 hours'), []);
        $store = new InMemoryRunStore($stale);

        // test
        $this->api($store, $this->guard(true), true, spy: $spy)->apiAction(new Request());

        // verify
        $this->assertTrue($spy->wasCalled());
        $this->assertNotSame($stale, $store->load());
    }

    #[Test]
    public function apiAction_servesARunYoungerThanADay(): void
    {
        // prepare
        $spy = new SpyCheck();

        // test
        $this->api(new InMemoryRunStore(new StoredRun(new DateTimeImmutable('-23 hours'), [])), $this->guard(true), true, spy: $spy)->apiAction(new Request());

        // verify
        $this->assertFalse($spy->wasCalled());
    }

    #[Test]
    public function apiAction_saysSoWhileTheFirstRunIsStillRunning(): void
    {
        // prepare
        $locks = new LockFactory(new InMemoryStore());
        $held  = $locks->createLock(AuditRunner::RUN_LOCK_KEY);
        $this->assertTrue($held->acquire());

        // test
        $response = $this->api(new InMemoryRunStore(), $this->guard(true), true, locks: $locks)->apiAction(new Request());
        $payload  = json_decode((string)$response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // verify
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('na', $payload['status']);
        $this->assertNull($payload['healthy']);
        $this->assertSame('No audit run stored yet; the next attempt starts within the hour.', $payload['message']);
    }

    #[Test]
    public function apiAction_answersAnEmpty404ToOtherMethodsAndLogsIt(): void
    {
        // prepare
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('notice')->with('Health check API request rejected.');
        $controller = $this->api(new InMemoryRunStore($this->storedRun()), $this->guard(true), true, $logger);

        // test
        $post = $controller->apiAction(Request::create('/health-check/api', 'POST'));
        $put  = $controller->apiAction(Request::create('/health-check/api', 'PUT'));

        // verify
        $this->assertSame(404, $post->getStatusCode());
        $this->assertSame('', $post->getContent());
        $this->assertSame(404, $put->getStatusCode());
    }

    #[Test]
    public function apiAction_logsARejectedRequest(): void
    {
        // prepare
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('notice')->with('Health check API request rejected.');

        // test
        $response = ($this->api(new InMemoryRunStore(), $this->guard(false), true, $logger))->apiAction(new Request());

        // verify
        $this->assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function apiAction_spendsTheAttemptOfTheApiNotTheOneOfTheMaintenanceTask(): void
    {
        // prepare
        $spy         = new SpyCheck();
        $locks       = new LockFactory(new InMemoryStore());
        $maintenance = $locks->createLock(AuditRunner::ATTEMPT_LOCK_KEY_PREFIX . AuditRunner::CALLER_MAINTENANCE, null, false);
        $this->assertTrue($maintenance->acquire());

        // test
        $this->api(new InMemoryRunStore(), $this->guard(true), true, spy: $spy, locks: $locks)->apiAction(new Request());

        // verify
        $this->assertTrue($spy->wasCalled());
        $this->assertFalse($locks->createLock(AuditRunner::ATTEMPT_LOCK_KEY_PREFIX . AuditRunner::CALLER_API)->acquire());
    }

    private function api(
        InMemoryRunStore $store,
        AccessGuard $guard,
        bool $enabled,
        LoggerInterface $logger = new NullLogger(),
        SpyCheck $spy = new SpyCheck(),
        ?LockFactory $locks = null,
    ): ApiController {
        $runner = new AuditRunner(new HealthCheckService([$spy], 5000), new HealthCheckService([], 5000), $store, $locks ?? new LockFactory(new InMemoryStore()), 120000);

        return new ApiController($runner, $guard, $enabled, $logger);
    }

    private function storedRun(): StoredRun
    {
        return new StoredRun(new DateTimeImmutable('-1 hour', new \DateTimeZone('Europe/Berlin')), [
            new CheckResult('Foo\\ApplicationLogErrorsCheck', Severity::Failure, null, 'Found 2379 errors in application logs in the last 24 hours.', ['error_count' => 2379, 'lookback_hours' => 24], 'logs:application_log_errors', 'Application Log Errors', 12),
            new CheckResult('Basilicom\\PimcorePluginHealthCheck\\Checks\\DatabaseAccessibleCheck'),
        ]);
    }

    private function guard(bool $adminSession): AccessGuard
    {
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn($adminSession);

        return new AccessGuard($session, self::KEY);
    }
}
