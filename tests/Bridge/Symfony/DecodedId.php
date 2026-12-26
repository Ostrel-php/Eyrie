<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Symfony\Component\HttpKernel\Event\RequestEvent;

/** An application that hides its identifiers: `/accounts/x1` is the account 1. */
final class DecodedId
{
    public function decode(RequestEvent $event): void
    {
        $id = $event->getRequest()->attributes->get('id');
        if (\is_string($id) && str_starts_with($id, 'x')) {
            $event->getRequest()->attributes->set('id', substr($id, 1));
        }
    }
}
