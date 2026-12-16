<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\Mysql;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\SqlFunction;
use Eyrie\Mapping\Unique;

/** Texts of every size, dates stored in three ways, and default values. */
#[Entity(table: 'my_books')]
#[Index('title', 'day')]
#[Index(expression: 'lower(isbn), title')]
final class Book
{
    public private(set) int $id;

    #[Generated('upper(isbn)')]
    #[Column(type: 'VARCHAR(20)')]
    public private(set) ?string $label;

    #[Column(type: 'DATE')]
    public \DateTimeImmutable $day;

    #[Column(type: 'TIMESTAMP')]
    public \DateTimeImmutable $opensAt;

    #[Column(default: 'now()')]
    public private(set) \DateTimeImmutable $createdAt;

    /** @param array<mixed> $tags */
    public function __construct(
        #[Unique]
        #[Column(type: 'VARCHAR(20)')]
        public string $isbn,
        public string $title,
        public \DateTimeImmutable $soldAt,
        public ?Shelf $shelf = null,
        #[Column(default: "'it''s new'")]
        public string $note = '',
        #[Column(type: 'NUMERIC(10, 2)', default: '9.5')]
        public float $price = 0.0,
        public array $tags = [],
        #[Column(default: 'true')]
        public bool $open = true,
        public int $stock = 0,
        public int $sold = 0,
    ) {
        $this->day = $this->opensAt = $soldAt;
    }

    /** @param array<mixed> $tags */
    #[SqlFunction(expression: "JSON_UNQUOTE(JSON_EXTRACT({0}, CONCAT('$.', {1})))")]
    public static function tag(array $tags, string $name): ?string
    {
        return isset($tags[$name]) && \is_scalar($tags[$name]) ? (string) $tags[$name] : null;
    }
}
