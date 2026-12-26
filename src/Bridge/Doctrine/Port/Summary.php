<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

/**
 * What a function does with the entities, in the order of the code.
 *
 * @internal
 */
final class Summary
{
    /** @var array<string, Event> */
    public array $events = [];
    public Value $returned;
    /** @var list<array{string, list<Value>, Event|null}> the calls of the methods of the project */
    public array $calls = [];

    public function __construct()
    {
        $this->returned = new Value();
    }

    public function add(Event $event): void
    {
        $this->events[$event->key()] ??= $event;
    }

    /** @return list<Event> */
    public function of(Act ...$acts): array
    {
        return array_values(array_filter($this->events, static fn (Event $event) => \in_array($event->act, $acts, true)));
    }
}
