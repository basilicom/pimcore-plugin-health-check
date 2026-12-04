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

use Basilicom\PimcorePluginHealthCheck\Security\PimcoreAdminSession;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class PimcoreAdminSessionTest extends TestCase
{
    #[Test]
    public function isAdmin_isFalseWhenTheSessionStorageFails(): void
    {
        // prepare
        $session = $this->createMock(SessionInterface::class);
        $session->method('getName')->willReturn('PHPSESSID');
        $session->method('get')->willThrowException(new RuntimeException('session storage is down'));
        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('PHPSESSID', 'session-id');

        // test / verify
        $this->assertFalse((new PimcoreAdminSession())->isAdmin($request));
    }
}
