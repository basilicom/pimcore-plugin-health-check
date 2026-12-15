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

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tells whether the Pimcore admin login in the session still waits for its second factor.
 *
 * Pimcore's own session lookup only rejects such a login in recent releases, so the bundle checks
 * it itself, against the same two token types Pimcore does. Only the class name of the stored
 * token is read: the token itself is unserialized by Pimcore, never here.
 */
final class PendingTwoFactor
{
    private const string SESSION_KEY = '_security_pimcore_admin';

    // the classic admin login's token while the second factor is pending; that bundle is optional
    private const string CLASSIC_PENDING_TOKEN = 'Pimcore\\Bundle\\AdminBundle\\Security\\Authentication\\Token\\TwoFactorRequiredToken';

    public static function isPending(Request $request): bool
    {
        if (!$request->hasPreviousSession()) {
            return false;
        }

        $serialized = $request->getSession()->get(self::SESSION_KEY);

        // a serialized object starts with its class: O:<length>:"<class>"
        if (!is_string($serialized) || preg_match('/^[OC]:\d+:"([^"]+)"/', $serialized, $matches) !== 1) {
            return false;
        }

        return is_a($matches[1], TwoFactorTokenInterface::class, true)
            || is_a($matches[1], self::CLASSIC_PENDING_TOKEN, true);
    }
}
