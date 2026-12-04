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

use Basilicom\PimcorePluginHealthCheck\Security\SharedSecret;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SharedSecretTest extends TestCase
{
    #[Test]
    public function isBlank_isTrueForAnEmptyOrWhitespaceOnlySecret(): void
    {
        // test / verify
        $this->assertTrue(SharedSecret::isBlank(''));
        $this->assertTrue(SharedSecret::isBlank(" \n"));
        $this->assertFalse(SharedSecret::isBlank('x'));
    }

    #[Test]
    public function isTooShort_measuresTheTrimmedSecretAgainstTheMinimumLength(): void
    {
        // test / verify
        $this->assertSame(16, SharedSecret::MIN_LENGTH);
        $this->assertTrue(SharedSecret::isTooShort('fifteen-chars-x'));
        $this->assertTrue(SharedSecret::isTooShort(" fifteen-chars-x\n"));
        $this->assertFalse(SharedSecret::isTooShort('sixteen-chars-xx'));
    }
}
