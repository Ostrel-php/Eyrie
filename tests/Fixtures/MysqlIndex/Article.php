<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Fixtures\MysqlIndex;

use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;

#[Entity(table: 'my_articles')]
#[Index(expression: 'lower(title), stock')]
final class Article
{
    public private(set) int $id;

    public function __construct(
        #[Column(type: 'VARCHAR(50)')]
        public string $title,
        public int $stock = 0,
    ) {
    }
}
