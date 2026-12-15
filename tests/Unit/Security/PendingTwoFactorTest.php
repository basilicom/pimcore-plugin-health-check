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

use Basilicom\PimcorePluginHealthCheck\Security\PendingTwoFactor;
use Basilicom\PimcorePluginHealthCheck\Tests\Fixtures\Security\CustomTwoFactorRequiredToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pimcore\Bundle\AdminBundle\Security\Authentication\Token\TwoFactorRequiredToken;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorToken;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

class PendingTwoFactorTest extends TestCase
{
    private const string FIREWALL = 'pimcore_admin';

    public static function setUpBeforeClass(): void
    {
        if (!class_exists(TwoFactorRequiredToken::class)) {
            require_once __DIR__ . '/../../Fixtures/AdminBundle/TwoFactorRequiredToken.php';
        }
    }

    #[Test]
    public function isPending_detectsTheTokenOfAPendingSecondFactor(): void
    {
        // prepare
        $token = new TwoFactorToken($this->completedLogin(), null, self::FIREWALL, ['google']);

        // test / verify
        $this->assertTrue(PendingTwoFactor::isPending($this->requestWithSession(serialize($token))));
    }

    #[Test]
    public function isPending_detectsTheClassicAdminLoginAndItsSubclasses(): void
    {
        // prepare
        $user     = new InMemoryUser('admin', null);
        $classic  = new TwoFactorRequiredToken($user, self::FIREWALL, []);
        $subclass = new CustomTwoFactorRequiredToken($user, self::FIREWALL, []);

        // test / verify
        $this->assertTrue(PendingTwoFactor::isPending($this->requestWithSession(serialize($classic))));
        $this->assertTrue(PendingTwoFactor::isPending($this->requestWithSession(serialize($subclass))));
    }

    #[Test]
    public function isPending_acceptsACompletedLogin(): void
    {
        // test / verify
        $this->assertFalse(PendingTwoFactor::isPending($this->requestWithSession(serialize($this->completedLogin()))));
    }

    #[Test]
    public function isPending_isFalseWithoutSessionOrToken(): void
    {
        // prepare
        $withoutCookie = new Request();
        $withoutCookie->setSession(new Session(new MockArraySessionStorage()));

        // test / verify
        $this->assertFalse(PendingTwoFactor::isPending(new Request()));
        $this->assertFalse(PendingTwoFactor::isPending($withoutCookie));
        $this->assertFalse(PendingTwoFactor::isPending($this->requestWithSession(null)));
        $this->assertFalse(PendingTwoFactor::isPending($this->requestWithSession(['not', 'a', 'token'])));
        $this->assertFalse(PendingTwoFactor::isPending($this->requestWithSession('not serialized')));
    }

    private function completedLogin(): PostAuthenticationToken
    {
        return new PostAuthenticationToken(new InMemoryUser('admin', null), self::FIREWALL, []);
    }

    private function requestWithSession(mixed $storedToken): Request
    {
        $session = new Session(new MockArraySessionStorage());

        if ($storedToken !== null) {
            $session->set('_security_' . self::FIREWALL, $storedToken);
        }

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set($session->getName(), 'session-id');

        return $request;
    }
}
