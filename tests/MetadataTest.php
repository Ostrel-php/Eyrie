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
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ForeignKey;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\Metadata;
use Eyrie\Mapping\PrimaryKey;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\ValueObject;
use Eyrie\Mapping\Version;
use Eyrie\Schema\EntitySchema;
use Eyrie\Sql\Postgres;
use Eyrie\Tests\Fixtures\Category;
use Eyrie\Tests\Fixtures\Email;
use Eyrie\Tests\Fixtures\Several\Invoice;
use Eyrie\Tests\Fixtures\Several\Money;
use PHPUnit\Framework\Attributes\DataProvider;

final class MetadataTest extends TestCase
{
    public function testSelfIsTheClassOfTheEntity(): void
    {
        self::assertSame(['kind' => 'many-to-one', 'target' => Category::class, 'names' => null, 'nullable' => true], Metadata::for(Category::class)->relation('parent'));
        self::assertSame(['id' => 'parent_id'], Metadata::for(Category::class)->columns('parent'));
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
        self::assertNull(Hydrator::for($entity::class, new Postgres())([1, null])->tags);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessageMatches('/::\$tags: the column does not hold JSON/');
        Hydrator::for($entity::class, new Postgres())([1, '{a,b}']);
    }

    /** @return iterable<string, array{object, string}> */
    public static function invalidMappings(): iterable
    {
        yield 'soft delete that is not a date' => [new #[Entity] class {
            public int $id;
            #[SoftDelete]
            public bool $deleted = false;
        }, 'must be a ?DateTimeImmutable to hold the date of deletion'];
        yield 'two tenants' => [new #[Entity] class {
            public int $id;
            #[Tenant]
            public int $shop;
            #[Tenant]
            public int $company;
        }, 'the only #[Tenant] of the entity'];
        yield 'tenant in a collection' => [new #[Entity] class {
            public int $id;
            /** @var list<Category> */
            #[Tenant, LinkedBy(Category::class, table: 'links')]
            public array $categories;
        }, 'must be a column or a many-to-one relation to hold the tenant'];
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
        yield 'entity in a value object' => [new #[Entity] class {
            public int $id;
            public Fixtures\Objects\WithEntity $place;
        }, 'WithEntity::$category: a value object cannot hold an entity'];
        yield 'value object that contains itself' => [new #[Entity] class {
            public int $id;
            public Fixtures\Objects\Recursive $tree;
        }, '$tree->parent: a Eyrie\Tests\Fixtures\Objects\Recursive cannot contain another one'];
        yield 'attribute of an entity in a value object' => [new #[Entity] class {
            public int $id;
            public Fixtures\Objects\Indexed $name;
        }, 'Indexed::$text: #[Index] is for the property of an entity, not of a value object'];
        yield 'check in a value object' => [new #[Entity] class {
            public int $id;
            public Fixtures\Objects\Checked $amount;
        }, 'Checked::$amount: #[Check] is for the property of an entity, not of a value object'];
        yield 'value object that can be null or empty' => [new #[Entity] class {
            public int $id;
            public ?Fixtures\Objects\Optional $options;
        }, 'so null cannot be told from an empty Eyrie\Tests\Fixtures\Objects\Optional'];
        yield 'type of several columns' => [new #[Entity] class {
            public int $id;
            #[Column(type: 'TEXT')]
            public Money $price;
        }, '$price has several columns: set their types, default values and comments in Eyrie\Tests\Fixtures\Several\Money'];
        yield 'comment of several columns' => [new #[Entity] class {
            public int $id;
            #[Column(comment: 'In cents')]
            public Money $price;
        }, '$price has several columns: set their types, default values and comments in Eyrie\Tests\Fixtures\Several\Money'];
        yield 'two properties with a column' => [new #[Entity] class {
            public int $id;
            public int $priceAmount;
            public Money $price;
        }, 'use the column "price_amount"'];
        yield 'value object without property' => [new #[Entity] class {
            public int $id;
            #[ValueObject]
            public \stdClass $data;
        }, 'stdClass has no property to store'];
        yield 'generated value object' => [new #[Entity] class {
            public int $id;
            #[Generated]
            public Money $price;
        }, '$price has several columns: it cannot be a version, nor be generated'];
        yield 'value object in a primary key' => [new #[Entity] class {
            #[PrimaryKey]
            public Money $price;
        }, '$price cannot be in a primary key'];
    }

    /** @return iterable<string, array{object, string}> */
    public static function invalidForeignKeys(): iterable
    {
        yield 'a single name' => [new #[Entity] class {
            public int $id;
            #[ForeignKey('invoice')]
            public Invoice $relation;
        }, "gives them by property, such as ['tenant' => 'invoice']"];
        yield 'a missing name' => [new #[Entity] class {
            public int $id;
            #[ForeignKey(['tenant' => 'tenant_id'])]
            public Invoice $relation;
        }, 'needs the column of "number", a part of the primary key of Eyrie\Tests\Fixtures\Several\Invoice'];
        yield 'an unknown name' => [new #[Entity] class {
            public int $id;
            #[ForeignKey(['tenant' => 'tenant_id', 'number' => 'number', 'code' => 'code'])]
            public Invoice $relation;
        }, 'must give one column to each property of the primary key of Eyrie\Tests\Fixtures\Several\Invoice: tenant, number'];
        yield 'the same column twice' => [new #[Entity] class {
            public int $id;
            #[ForeignKey(['tenant' => 'invoice', 'number' => 'invoice'])]
            public Invoice $relation;
        }, 'must give one column to each property'];
    }

    #[DataProvider('invalidForeignKeys')]
    public function testInvalidForeignKeyIsRejected(object $entity, string $message): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);
        Metadata::for($entity::class)->columns('relation');
    }

    public function testAPrimaryKeyCannotReferToItself(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('The primary key of Eyrie\Tests\Fixtures\Objects\OwnKey refers to itself');
        Metadata::for(Fixtures\Objects\OwnKey::class)->keyColumns();
    }

    public function testTheTenantAndTheDateOfDeletionAreIndexed(): void
    {
        $tables = EntitySchema::fromPaths([__DIR__.'/Fixtures/NativeSchema', __DIR__.'/Fixtures/Native']);

        self::assertContains(['columns' => ['shop_id'], 'unique' => false], $tables['badges']->indexes);
        self::assertSame(['The unique key (code) of '.Fixtures\NativeSchema\Badge::class.' does not contain its #[Tenant]: two tenants cannot have the same value'], $tables['badges']->warnings);
        self::assertSame([], $tables['native_articles']->warnings);
        self::assertSame([['columns' => ['shop_id', 'deleted_at'], 'unique' => false]], array_values(array_filter($tables['native_articles']->indexes, static fn (array $index) => \in_array('shop_id', $index['columns'], true) && !$index['unique'])), 'the index of the tenant also serves its foreign key');
        self::assertContains(['columns' => ['shop_id', 'deleted_at'], 'unique' => false], $tables['native_comments']->indexes);
        self::assertSame([['columns' => ['deleted_at'], 'unique' => false]], $tables['notes']->indexes);
        self::assertSame([['columns' => ['deleted_at', 'title'], 'unique' => false]], $tables['memos']->indexes, 'the index declared does the work');
    }

    #[DataProvider('invalidMappings')]
    public function testInvalidMappingIsRejected(object $entity, string $message): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);
        Metadata::for($entity::class);
    }
}
