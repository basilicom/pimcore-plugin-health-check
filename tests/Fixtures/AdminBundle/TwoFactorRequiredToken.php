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

namespace Pimcore\Bundle\AdminBundle\Security\Authentication\Token;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Stand-in for the token pimcore/admin-ui-classic-bundle stores while the second factor is pending.
 * That bundle is not a dependency of this one, so tests load this file only when it is missing.
 */
class TwoFactorRequiredToken extends PostAuthenticationToken
{
}
