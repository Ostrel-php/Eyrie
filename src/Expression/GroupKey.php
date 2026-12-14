<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/**
 * The key of a group: the first parameter of the result closure of groupBy().
 *
 * @internal
 */
final readonly class GroupKey implements Node
{
}
