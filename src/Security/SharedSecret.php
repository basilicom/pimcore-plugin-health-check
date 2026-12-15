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

namespace Basilicom\PimcorePluginHealthCheck\Security;

/**
 * Runtime view of a configured secret. A value read from an environment variable is not visible
 * while the container is built, so the configuration cannot reject an empty or short one there.
 */
final class SharedSecret
{
    public const int MIN_LENGTH = 16;

    /** Empty or whitespace only. */
    public static function isBlank(string $secret): bool
    {
        return trim($secret) === '';
    }

    /** Shorter than MIN_LENGTH once trimmed; a blank secret is too short as well. */
    public static function isTooShort(string $secret): bool
    {
        return strlen(trim($secret)) < self::MIN_LENGTH;
    }
}
