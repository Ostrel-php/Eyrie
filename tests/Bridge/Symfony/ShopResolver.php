<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Tests\Fixtures\Accounts\Shop;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/** The resolver that an application wrote for its own entity, before Eyrie had one: it still decides. */
final class ShopResolver implements ValueResolverInterface
{
    /** @return list<Shop> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return Shop::class === $argument->getType() ? [new Shop('of the application')] : [];
    }
}
