<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Exception\MappingException;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ManyToMany;
use Eyrie\Mapping\Metadata;
use Eyrie\Mapping\OneToOne;
use Eyrie\Mapping\Version;
use Eyrie\Tests\Fixtures\Category;
use PHPUnit\Framework\Attributes\DataProvider;

final class MetadataTest extends TestCase
{
    public function testSelfIsTheClassOfTheEntity(): void
    {
        self::assertSame(['kind' => 'many-to-one', 'target' => Category::class, 'column' => 'parent_id', 'nullable' => true], Metadata::for(Category::class)->relation('parent'));
    }

    /** @return iterable<string, array{object, string}> */
    public static function invalidMappings(): iterable
    {
        yield 'one-to-one that cannot be null' => [new #[Entity] class {
            public int $id;
            #[OneToOne(mappedBy: 'parent')]
            public Category $category;
        }, 'must be typed with a nullable entity'];
        yield 'collection that is not an array' => [new #[Entity] class {
            public int $id;
            #[ManyToMany(Category::class, table: 'links')]
            public Category $categories;
        }, 'must be an array to hold a collection'];
        yield 'link table with a single column' => [new #[Entity] class {
            public int $id;
            /** @var list<Category> */
            #[ManyToMany(Category::class, table: 'links', column: 'category_id')]
            public array $categories;
        }, 'set column and targetColumn'];
        yield 'version that is not an int' => [new #[Entity] class {
            public int $id;
            #[Version]
            public ?int $version;
        }, 'must be an int to hold a version'];
    }

    #[DataProvider('invalidMappings')]
    public function testInvalidMappingIsRejected(object $entity, string $message): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);
        Metadata::for($entity::class);
    }
}
