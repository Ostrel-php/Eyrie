<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Exception;

/** The entity was changed or deleted since it was loaded: load it again before writing it. */
final class StaleEntityException extends \RuntimeException implements EyrieException
{
    public function __construct(public readonly object $entity, int|string $id)
    {
        parent::__construct(\sprintf('%s %s was changed or deleted since it was loaded', $entity::class, $id));
    }
}
