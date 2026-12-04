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

namespace Basilicom\PimcorePluginHealthCheck\Tests\Unit\Security;

use Basilicom\PimcorePluginHealthCheck\Security\AccessGuard;
use Basilicom\PimcorePluginHealthCheck\Security\AdminSessionInterface;
use Basilicom\PimcorePluginHealthCheck\Util\LogThrottle;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

class AccessGuardTest extends TestCase
{
    private const string KEY = 'a-valid-api-key-of-16-chars-or-more';

    #[Test]
    public function grantsApiAccess_acceptsTheCorrectHeaderKeyWithoutTouchingTheSession(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->expects($this->never())->method('isAdmin');
        $guard   = new AccessGuard($session, self::KEY);
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, self::KEY);

        // test / verify
        $this->assertTrue($guard->grantsApiAccess($request));
    }

    #[Test]
    public function grantsApiAccess_neverReadsTheKeyFromTheQueryString(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(false);
        $guard = new AccessGuard($session, self::KEY);

        // test / verify
        $this->assertFalse($guard->grantsApiAccess(new Request(['api_key' => self::KEY])));
    }

    #[Test]
    public function grantsApiAccess_fallsBackToTheAdminSessionForAWrongOrMissingKey(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(true);
        $guard   = new AccessGuard($session, self::KEY);
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, 'wrong');

        // test / verify
        $this->assertTrue($guard->grantsApiAccess($request));
        $this->assertTrue($guard->grantsApiAccess(new Request()));
    }

    #[Test]
    public function grantsApiAccess_isFalseWithoutKeyAndWithoutAdminSession(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(false);

        // test / verify
        $this->assertFalse((new AccessGuard($session, self::KEY))->grantsApiAccess(new Request()));
        $this->assertFalse((new AccessGuard($session, null))->grantsApiAccess(new Request()));
    }

    #[Test]
    public function grantsApiAccess_ignoresTheHeaderWhenNoKeyIsConfigured(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(false);
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, 'anything');

        // test / verify
        $this->assertFalse((new AccessGuard($session, null))->grantsApiAccess($request));
    }

    #[Test]
    public function grantsDashboardAccess_acceptsTheAdminSessionOnlyAndIgnoresTheKey(): void
    {
        // prepare
        $admin = $this->createMock(AdminSessionInterface::class);
        $admin->method('isAdmin')->willReturn(true);
        $nobody = $this->createMock(AdminSessionInterface::class);
        $nobody->method('isAdmin')->willReturn(false);
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, self::KEY);

        // test / verify
        $this->assertTrue((new AccessGuard($admin, self::KEY))->grantsDashboardAccess(new Request()));
        $this->assertFalse((new AccessGuard($nobody, self::KEY))->grantsDashboardAccess($request));
    }

    #[Test]
    public function grantsApiAccess_rejectsAnyHeaderWhenTheConfiguredKeyIsBlank(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, '');

        // test / verify
        $this->assertFalse((new AccessGuard($session, '', $logger))->grantsApiAccess($request));
    }

    #[Test]
    public function grantsApiAccess_rejectsTheMatchingHeaderWhenTheConfiguredKeyIsTooShort(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, 'short');

        // test / verify
        $this->assertFalse((new AccessGuard($session, 'short', $logger))->grantsApiAccess($request));
    }

    #[Test]
    public function grantsApiAccess_logsAnUnusableKeyAtMostOnceAnHour(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $guard   = new AccessGuard($session, 'short', $logger, new LogThrottle(new ArrayAdapter()));
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, 'short');

        // test
        foreach ([1, 2, 3] as $ignored) {
            $this->assertFalse($guard->grantsApiAccess($request));
        }
    }

    #[Test]
    public function grantsApiAccess_staysQuietAboutAnUnusableKeyWhenNoHeaderIsPresented(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        // test / verify
        $this->assertTrue((new AccessGuard($session, '', $logger))->grantsApiAccess(new Request()));
    }

    #[Test]
    public function grantsApiAccess_trimsTheConfiguredKey(): void
    {
        // prepare
        $session = $this->createMock(AdminSessionInterface::class);
        $session->method('isAdmin')->willReturn(false);
        $request = new Request();
        $request->headers->set(AccessGuard::API_KEY_HEADER, self::KEY);

        // test / verify
        $this->assertTrue((new AccessGuard($session, self::KEY . "\n"))->grantsApiAccess($request));
    }
}
