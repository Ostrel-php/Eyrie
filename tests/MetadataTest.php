<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Exception\MappingException;
use Eyrie\Hydrator;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\Metadata;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\ValueObject;
use Eyrie\Mapping\Version;
use Eyrie\Tests\Fixtures\Category;
use Eyrie\Tests\Fixtures\Email;
use PHPUnit\Framework\Attributes\DataProvider;

final class MetadataTest extends TestCase
{
    public function testSelfIsTheClassOfTheEntity(): void
    {
        self::assertSame(['kind' => 'many-to-one', 'target' => Category::class, 'column' => 'parent_id', 'nullable' => true], Metadata::for(Category::class)->relation('parent'));
    }

    public function testAnUnknownOptionOfAnIndexIsRejected(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unknown option of an index: wher');
        new Index('name', wher: 'active');
    }

    public function testAColumnThatCannotBeReadNamesItsProperty(): void
    {
        $entity = new #[Entity] class {
            public int $id = 1;
            /** @var list<string>|null */
            public ?array $tags = null;
        };
        self::assertNull(Hydrator::for($entity::class)([1, null])->tags);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessageMatches('/::\$tags: the column does not hold JSON/');
        Hydrator::for($entity::class)([1, '{a,b}']);
    }

    /** @return iterable<string, array{object, string}> */
    public static function invalidMappings(): iterable
    {
        yield 'one-to-one that cannot be null' => [new #[Entity] class {
            public int $id;
            #[ReferencedBy(Category::class, 'parent')]
            public Category $category;
        }, 'must be an array, or ?Eyrie\Tests\Fixtures\Category'];
        yield 'collection that is not an array' => [new #[Entity] class {
            public int $id;
            #[LinkedBy(Category::class, table: 'links')]
            public Category $categories;
        }, 'must be an array to hold the linked entities'];
        yield 'link table with a single column' => [new #[Entity] class {
            public int $id;
            /** @var list<Category> */
            #[LinkedBy(Category::class, table: 'links', column: 'category_id')]
            public array $categories;
        }, 'set column and targetColumn'];
        yield 'object that is not a value' => [new #[Entity] class {
            public int $id;
            public \stdClass $data;
        }, '$data: a stdClass cannot be stored in a column. Add #[ValueObject]'];
        yield 'enum without values' => [new #[Entity] class {
            public int $id;
            public \Random\IntervalBoundary $boundary;
        }, 'cannot be stored in a column'];
        yield 'value object without its method' => [new #[Entity] class {
            public int $id;
            #[ValueObject(from: 'of')]
            public \stdClass $data;
        }, 'needs of() and __toString'];
        yield 'value object that is not a class' => [new #[Entity] class {
            public int $id;
            #[ValueObject(from: 'of')]
            public string $data;
        }, 'is for a property typed with a class, not string'];
        yield 'two conversions of a class' => [new #[Entity] class {
            public int $id;
            #[ValueObject(from: '__construct', to: 'value')]
            public Email $first;
            #[ValueObject(from: '__construct', to: 'domain')]
            public Email $second;
        }, 'two different #[ValueObject]'];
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
