<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures;

use Eyrie\Mapping\Entity;

/** Property hooks: the table holds the raw values. */
#[Entity(table: 'hooked')]
final class Hooked
{
    public private(set) int $id;

    public string $name {
        get => strtoupper($this->name);
        set => trim($value).'!';
    }

    /** Virtual: not a column. */
    public string $label {
        get => "{$this->name} {$this->id}";
    }

    public function __construct(string $name, private string $secret = 'secret')
    {
        $this->name = $name;
    }

    public function secret(): string
    {
        return $this->secret;
    }
}
