<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Shop\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/** Sends the peak memory of each request in a header, for run.php. */
final class MeasureListener
{
    #[AsEventListener(priority: 4096)]
    public function start(RequestEvent $event): void
    {
        memory_reset_peak_usage();
    }

    #[AsEventListener(priority: -4096)]
    public function stop(ResponseEvent $event): void
    {
        $event->getResponse()->headers->set('X-Memory-Kb', (string) intdiv(memory_get_peak_usage(), 1024));
    }
}
