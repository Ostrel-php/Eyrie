<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

/**
 * How the code gets an entity.
 *
 * @internal
 */
enum Origin
{
    case Created;
    /** Read by a query, by `find()`, or given by the framework. */
    case Loaded;
    case Parameter;
    /** The object of the method. */
    case This;
    /** A variable that receives what another expression gives: see Root::$sources. */
    case Variable;
    case Unknown;
}
