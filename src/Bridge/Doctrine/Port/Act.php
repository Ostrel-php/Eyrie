<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

/** @internal */
enum Act
{
    case Read;
    case Write;
    /** An entity is added to a collection. */
    case Add;
    case Take;
    case Persist;
    case Remove;
    case Flush;
    /** The entities given to a template. */
    case Render;
}
