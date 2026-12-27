<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use App\User;
use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mapping\FieldType;
use Eyrie\Document\Mapping\ListOf;
use Eyrie\Document\Mapping\StoredAs;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\Generated;
use Eyrie\Mapping\Index;
use Eyrie\Mapping\PrimaryKey;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\SoftDelete;
use Eyrie\Mapping\Tenant;
use Eyrie\Mapping\ValueObject;
use Eyrie\Mapping\Version;
use Eyrie\Tests\Document\Fixtures\Address;
use Eyrie\Tests\Document\Fixtures\Article;
use Eyrie\Tests\Document\Fixtures\Customer;
use Eyrie\Tests\Document\Fixtures\Line;
use Eyrie\Tests\Document\Fixtures\Order;
use Eyrie\Tests\Document\Fixtures\Status;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\Attributes\DataProvider;

final class DocumentMetadataTest extends DocumentTestCase
{
    public function testReadsTheMappingOfAClass(): void
    {
        $meta = DocumentMetadata::for(Order::class);

        self::assertSame('orders', $meta->collection);
        self::assertSame(['id', '_id'], [$meta->key->property, $meta->key->stored]);
        self::assertSame('created', $meta->fields['createdAt']->stored);
        self::assertSame([FieldType::OBJECT, true], [$meta->fields['billing']->type->kind, $meta->fields['billing']->type->nullable]);
        self::assertSame([FieldType::LIST, Line::class], [$meta->fields['lines']->type->kind, $meta->fields['lines']->type->element?->class]);
        self::assertSame(FieldType::REFERENCE, $meta->fields['customer']->type->kind);
        self::assertSame('not_an_order', DocumentMetadata::for(NotAnOrder::class)->collection);
    }

    public function testReadsTheIndexes(): void
    {
        self::assertSame([
            ['properties' => ['author', 'title'], 'fields' => ['author', 'title'], 'optional' => ['author'], 'unique' => false],
            ['properties' => ['lines.sku'], 'fields' => ['lines.sku'], 'optional' => [], 'unique' => false],
            ['properties' => ['title'], 'fields' => ['title'], 'optional' => [], 'unique' => true],
        ], DocumentMetadata::for(Article::class)->indexes);
    }

    /** @param class-string $class */
    #[DataProvider('mistakes')]
    public function testRefusesAMapping(string $class, string $message): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);

        DocumentMetadata::for($class);
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function mistakes(): iterable
    {
        yield 'no attribute' => [Address::class, 'has no #[Document] attribute'];
        yield 'an entity too' => [(new #[Document(), Entity] class {
            public int $id;
        })::class, 'has #[Entity] and #[Document]'];
        yield 'no key' => [(new #[Document] class {
            public int $number;
        })::class, 'has no key'];
        yield 'two keys' => [(new #[Document] class {
            #[PrimaryKey] public int $a;
            #[PrimaryKey] public int $b;
        })::class, 'two #[PrimaryKey]'];
        yield 'null key' => [(new #[Document] class {
            public ?int $id;
        })::class, 'cannot be the key of a document'];
        yield 'named key' => [(new #[Document] class {
            #[StoredAs('number')] public int $id;
        })::class, 'it is always stored in _id'];
        yield 'dotted name' => [(new #[Document] class {
            public int $id;
            #[StoredAs('a.b')] public int $a;
        })::class, '"a.b" is not the name of a field'];
        yield 'same name' => [(new #[Document] class {
            public int $id;
            #[StoredAs('b')] public int $a;
            public int $b;
        })::class, 'are stored in the field "b"'];
        yield 'union' => [(new #[Document] class {
            public int $id;
            public int|string $a;
        })::class, 'must have a single named type'];
        yield 'list of a scalar' => [(new #[Document] class {
            public int $id;
            #[ListOf('int')] public string $a;
        })::class, 'must be an array to have #[ListOf]'];
        yield 'class without conversion' => [(new #[Document] class {
            public int $id;
            /** @var \ArrayObject<int, int> */
            public \ArrayObject $a;
        })::class, 'a ArrayObject cannot be stored'];
        yield 'entity' => [(new #[Document] class {
            public int $id;
            public User $user;
        })::class, 'is an entity, stored in another database'];
        yield 'column' => [(new #[Document] class {
            public int $id;
            #[Column('a')] public int $a;
        })::class, '#[StoredAs] gives the name of a field'];
        yield 'generated' => [(new #[Document] class {
            public int $id;
            #[Generated] public int $a;
        })::class, 'MongoDB computes no value'];
        yield 'version' => [(new #[Document] class {
            public int $id;
            #[Version] public string $a;
        })::class, 'must be an int to hold a version'];
        yield 'soft delete' => [(new #[Document] class {
            public int $id;
            #[SoftDelete] public \DateTimeImmutable $a;
        })::class, 'must be a ?DateTimeImmutable'];
        yield 'tenant' => [(new #[Document] class {
            public int $id;
            #[Tenant] public Address $a;
        })::class, 'must be a value or a document to hold the tenant'];
        yield 'collection of entities' => [(new #[Document] class {
            public int $id;
            /** @var list<User> */ #[ReferencedBy(User::class, 'id')] public array $a;
        })::class, 'is not a document'];
        yield 'index in SQL' => [(new #[Document] #[Index('id', where: 'id > 5')] class {
            public int $id;
        })::class, 'the options of an index are written in SQL'];
        yield 'index of nothing' => [(new #[Document] #[Index] class {
            public int $id;
        })::class, 'an index on a document gives its properties'];
        yield 'index of an unknown property' => [(new #[Document] #[Index('name')] class {
            public int $id;
        })::class, '$name is not a stored property'];
        yield 'index of a part of a value' => [(new #[Document] #[Index('id.name')] class {
            public int $id;
        })::class, '$id is not an embedded object'];
        yield 'single document' => [(new #[Document] class {
            public int $id;
            #[ReferencedBy(Order::class, 'customer')] public Order $a;
        })::class, 'when a single one refers to this document'];
        yield 'ordered single document' => [(new #[Document] class {
            public int $id;
            #[ReferencedBy(Order::class, 'customer', orderBy: ['id' => \SortDirection::Ascending])] public ?Order $a;
        })::class, 'orderBy and indexBy are for a collection'];
    }

    public function testRefusesADocumentInAnEmbeddedObject(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('an embedded object cannot hold a document');

        DocumentMetadata::embedded((new #[ValueObject] class {
            public Customer $customer;
        })::class);
    }

    public function testRefusesAKeyInAnEmbeddedObject(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('#[PrimaryKey] is for the property of a document');

        DocumentMetadata::embedded((new #[ValueObject] class {
            #[PrimaryKey] public int $id;
        })::class);
    }

    public function testStoresAList(): void
    {
        $type = new FieldType(FieldType::LIST, 'array', false, FieldType::value('string', false));

        self::assertSame(['b', 'c'], DocumentHydrator::write([1 => 'b', 4 => 'c'], $type));
    }

    /** @param array<string, mixed> $document */
    #[DataProvider('damagedDocuments')]
    public function testRefusesAStoredValue(array $document, string $message): void
    {
        $complete = ['_id' => 7, 'number' => 'N7', 'total' => 1, 'paid' => true, 'status' => 'open', 'created' => new UTCDateTime(0), 'shipping' => ['city' => 'Paris'], 'lines' => [], 'tags' => [], 'data' => []];

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);

        DocumentHydrator::document(Order::class, array_filter($document + $complete, static fn (mixed $value) => null !== $value));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function damagedDocuments(): iterable
    {
        yield 'missing' => [['total' => null], 'Order 7: the field "total" of Eyrie\Tests\Document\Fixtures\Order is missing, and cannot be null'];
        yield 'missing in an object' => [['shipping' => ['zip' => '75001']], 'the field "city" of Eyrie\Tests\Document\Fixtures\Address is missing'];
        yield 'text' => [['total' => '12'], 'the field "total" of Eyrie\Tests\Document\Fixtures\Order holds string instead of a value of the type int'];
        yield 'fraction' => [['total' => 1.5], 'holds float instead of a value of the type int'];
        yield 'date' => [['created' => '2026-01-01'], 'holds string instead of a value of the type DateTimeImmutable'];
        yield 'enum' => [['status' => 'lost'], '"lost" is not a valid backing value'];
        yield 'object' => [['shipping' => 'Paris'], 'holds string instead of an object'];
        yield 'list with keys' => [['tags' => ['a' => 'php']], 'holds array instead of a list'];
    }

    public function testReadsTheNumbersOfOtherApplications(): void
    {
        $document = DocumentHydrator::document(Order::class, ['_id' => 7.0, 'number' => 'N7', 'total' => 12.0, 'paid' => true, 'status' => 'open', 'created' => new UTCDateTime(0), 'shipping' => ['city' => 'Paris'], 'lines' => [['sku' => 'A', 'quantity' => 1.0, 'minimum' => 1, 'price' => 2, 'marks' => []]], 'tags' => [], 'data' => ['at' => new UTCDateTime(1000)]]);

        self::assertSame([7, 12, 1, 2.0], [$document->id, $document->total, $document->lines[0]->quantity, $document->lines[0]->price]);
        self::assertEquals(['at' => new \DateTimeImmutable('@1')], $document->data);
    }

    #[DataProvider('refusedValues')]
    public function testRefusesAValueToStore(mixed $value, FieldType $type, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        DocumentHydrator::write($value, $type);
    }

    /** @return iterable<string, array{mixed, FieldType, string}> */
    public static function refusedValues(): iterable
    {
        $list = static fn (string $class) => new FieldType(FieldType::LIST, 'array', false, FieldType::value($class, false));

        yield 'text among integers' => [[1, '2'], $list('int'), 'int expected, string given'];
        yield 'null in a list' => [[null], $list('string'), 'a null cannot be stored here'];
        yield 'other enum' => [['open'], $list(Status::class), 'Status expected, string given'];
        yield 'resource' => [\STDIN, FieldType::value('mixed'), 'a value expected'];
        yield 'object' => [new \ArrayObject(), FieldType::value('mixed'), 'a value that can be stored expected, ArrayObject given'];
    }

    public function testAReferenceOnlyKnowsItsKey(): void
    {
        $customer = self::store()->reference(Customer::class, 5);

        self::assertSame(5, $customer->id);
        self::assertSame(5, DocumentHydrator::key($customer));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('only its key is known');
        $customer->name; // @phpstan-ignore expr.resultUnused (it throws)
    }

    public function testADocumentWithoutKeyIsNotAReference(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has no key yet: insert it first');

        DocumentHydrator::key(new NotAnOrder());
    }
}

#[Document]
final class NotAnOrder
{
    public ObjectId $id;
}
