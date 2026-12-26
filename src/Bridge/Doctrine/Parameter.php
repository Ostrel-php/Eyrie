<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine;

use PhpParser\Node\Expr;

/**
 * A value given by setParameter(), as the code writes it.
 *
 * @internal
 */
final readonly class Parameter
{
    /** @param bool $findsNull whether null finds the rows without a value, as in findBy(), and unlike SQL */
    public function __construct(public Expr $value, public ParameterType $type = ParameterType::Unknown, public bool $isNullable = true, public bool $findsNull = false)
    {
    }
}
