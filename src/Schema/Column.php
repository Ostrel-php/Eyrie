<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Schema;

/** @internal */
final readonly class Column
{
    /**
     * @param string       $type       normalized by ColumnType, such as `bigint`
     * @param string|null  $generated  the expression of a column computed from its row
     * @param list<string> $compatible base types already in a database that hold the same PHP values
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable = false,
        public ?string $default = null,
        public bool $identity = false,
        public array $compatible = [],
        public ?string $generated = null,
        public ?string $comment = null,
    ) {
    }

    public function withDefault(string $default): self
    {
        return new self($this->name, $this->type, $this->nullable, $default, $this->identity, $this->compatible, $this->generated, $this->comment);
    }

    public function commented(?string $comment): self
    {
        return new self($this->name, $this->type, $this->nullable, $this->default, $this->identity, $this->compatible, $this->generated, null === $comment ? null : Table::line($comment));
    }

    public function computedBy(?string $expression): self
    {
        return new self($this->name, $this->type, $this->nullable, $this->default, $this->identity, $this->compatible, $expression, $this->comment);
    }
}
