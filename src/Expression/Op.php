<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Expression;

/** @internal */
enum Op
{
    case Eq;
    case Neq;
    case Lt;
    case Lte;
    case Gt;
    case Gte;
    case And;
    case Or;
    case Add;
    case Sub;
    case Mul;
    case Div;
    case Mod;
    case Concat;
    case Coalesce;
}
