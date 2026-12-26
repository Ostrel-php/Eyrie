<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

/**
 * What the code does with a query builder, from its creation to the queries that it runs.
 *
 * @internal
 */
final class Track
{
    /** @var list<Step> */
    public array $steps = [];
    /** Why it cannot be converted. */
    public ?string $error = null;
    /** Another query starts from this one, or it is run several times: the code keeps a variable. */
    public bool $isShared = false;
    /** The name of the variable that holds the query of Eyrie. */
    public string $name = 'query';

    /** The number of steps of the builder that it copies, at the time of the copy. */
    public int $copiedAt = 0;
    /** The method of the project that gives its first state. */
    public ?string $method = null;
    /** What has to receive the database of the queries. */
    public ?\PhpParser\Node $holder = null;

    /** @var list<string> the other variables that hold the same query, once `$variable` is no longer read */
    public array $aliases = [];

    /** @param string|null $variable null when the query runs where it is written */
    public function __construct(public ?string $variable = null, public readonly int $loops = 0)
    {
    }

    public function fail(string $reason): void
    {
        $this->error ??= $reason;
    }
}
