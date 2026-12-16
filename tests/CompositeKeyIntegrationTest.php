<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Bridge\Ostrel\QueryPaginator;
use Eyrie\Database;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\Metadata;
use Eyrie\Mapping\PrimaryKey;
use Eyrie\Schema\Migrations;
use Eyrie\Tests\Fixtures\Composite\Article;
use Eyrie\Tests\Fixtures\Composite\Basket;
use Eyrie\Tests\Fixtures\Composite\Delivery;
use Eyrie\Tests\Fixtures\Composite\Line;
use Eyrie\Tests\Fixtures\Composite\Setting;
use Ostrel\Pagination\CursorPagination;
use Ostrel\Pagination\Pagination;
use Ostrel\Sorting\Sort;

/** Primary keys made of several properties, or of relations, on the tables that the migrations create. */
final class CompositeKeyIntegrationTest extends TestCase
{
    private Database $database;
    private Basket $basket;
    private Basket $other;

    protected function setUp(): void
    {
        if (false === getenv('DB_DSN')) {
            self::markTestSkipped('DB_DSN missing: run with make test');
        }
        $this->database = self::db(new \PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD')));
        $this->database->pdo->beginTransaction();
        $this->database->pdo->exec('CREATE SCHEMA composite; SET LOCAL search_path TO composite, public');
        $this->database->pdo->exec(implode("\n", $this->migrations()->check()));
        [$pen, $ink, $pad] = [new Article('pen', 2), new Article('ink', 9), new Article('pad', 5)];
        $this->database->insert(
            $this->basket = new Basket('first'), $this->other = new Basket('second'), $pen, $ink, $pad,
            new Line($this->basket, $pen, 3), new Line($this->basket, $ink, 1), new Line($this->other, $pen, 10),
            new Delivery($this->basket, 'Paris'),
            new Setting('acme', 'color', 'red'), new Setting('acme', 'size', 'XL'), new Setting('umbrella', 'color', 'white'),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->pdo->rollBack();
        }
    }

    public function testTheMigrationsCreateTheKeys(): void
    {
        self::assertSame([], $this->migrations()->check());
        self::assertSame([
            ['PRIMARY KEY (basket_id, article_id)'],
            ['PRIMARY KEY (tenant, name)'],
        ], $this->database->fetchAll("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE contype = 'p' AND conrelid IN ('basket_lines'::regclass, 'settings'::regclass) ORDER BY 1", []));
        self::assertSame([['article_id'], ['basket_id, article_id']], $this->database->fetchAll("SELECT substring(indexdef from '\\((.*)\\)') FROM pg_indexes WHERE tablename = 'basket_lines' ORDER BY 1", []), 'the primary key serves the searches by basket');
    }

    public function testEntitiesAreUpdatedAndDeletedByTheirKey(): void
    {
        $lines = $this->database->from(Line::class)->orderBy(static fn (Line $l) => $l->quantity);
        [$ink, $pen] = $lines->toList();
        self::assertSame([$this->basket->id, 'ink'], [$ink->basket->id, $ink->article->code], 'the relations of the key are known without include()');

        $ink->quantity = 4;
        $this->database->update($ink);
        $changes = $this->database->track($pen);
        $pen->quantity = 5;
        self::assertSame(1, $changes->save());
        self::assertSame([4, 5, 10], $lines->select(static fn (Line $l) => $l->quantity)->toList());

        $this->database->delete($pen);
        self::assertSame(['ink', 'pen'], $lines->select(static fn (Line $l) => $l->article->code)->toList());

        $this->expectException(StaleEntityException::class);
        $this->expectExceptionMessage("Line {$this->basket->id}, pen was changed or deleted");
        $this->database->update($pen);
    }

    public function testAReferenceHasACompositeKey(): void
    {
        $this->database->delete($this->database->reference(Setting::class, ['tenant' => 'acme', 'name' => 'color']));
        self::assertSame(['size', 'color'], $this->database->from(Setting::class)->orderByDescending(static fn (Setting $s) => $s->name)->select(static fn (Setting $s) => $s->name)->toList());

        $line = $this->database->reference(Line::class, ['basket' => $this->basket, 'article' => 'pen']);
        self::assertSame($this->basket, $line->basket);
        self::assertSame('pen', $line->article->code);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is composite: give its values by property');
        $this->database->reference(Setting::class, 'acme');
    }

    public function testSetBasedStatementsUseEveryColumnOfTheKey(): void
    {
        $settings = $this->database->from(Setting::class)->orderBy(static fn (Setting $s) => $s->value);
        self::assertSame(1, $settings->take(1)->update(static fn (Setting $s) => ['value' => 'changed']));
        self::assertSame(1, $settings->take(1)->delete());
        self::assertSame(['red', 'white'], $settings->select(static fn (Setting $s) => $s->value)->toList());
    }

    public function testRelationsToEntitiesWithACompositeKey(): void
    {
        $baskets = $this->database->from(Basket::class)->orderBy(static fn (Basket $b) => $b->id);
        $loaded = $baskets->include(static fn (Basket $b) => $b->lines, static fn (Line $l) => $l->article)->include(static fn (Basket $b) => $b->delivery)->toList();

        self::assertSame([['ink', 9], ['pen', 2]], array_map(static fn (Line $l) => [$l->article->code, $l->article->price], $loaded[0]->lines), 'ordered by key');
        self::assertSame('Paris', $loaded[0]->delivery?->address);
        self::assertSame($loaded[0]->id, $loaded[0]->delivery->basket->id);
        self::assertNull($loaded[1]->delivery);

        self::assertSame([$this->basket->id], array_column($baskets->where(static fn (Basket $b) => 2 === \count($b->lines) && null !== $b->delivery)->toList(), 'id'));
        self::assertSame([$this->other->id], array_column($baskets->where(static fn (Basket $b) => array_any($b->lines, static fn (Line $l) => 'pen' === $l->article->code && $l->quantity > 5))->toList(), 'id'));
        self::assertSame(2, $this->database->from(Line::class)->where(fn (Line $l) => $l->basket === $this->basket)->count());
    }

    public function testPagesEndWithTheWholeKey(): void
    {
        $paginator = new QueryPaginator();
        $settings = $this->database->from(Setting::class);
        $names = static fn (array $items) => array_map(static fn (mixed $s) => $s instanceof Setting ? $s->tenant.'.'.$s->name : '', $items);
        self::assertSame(['acme.color', 'umbrella.color', 'acme.size'], $names($paginator->paginate($settings, new Pagination(), Sort::fromString('name', ['name']))->items));

        $first = $paginator->paginateByCursor($settings, new CursorPagination(itemsPerPage: 2));
        self::assertSame(['acme.color', 'acme.size'], $names($first->items));
        self::assertSame(['umbrella.color'], $names($paginator->paginateByCursor($settings, new CursorPagination($first->next, 2))->items));
        self::assertCount(1, $paginator->paginateByCursor($this->database->from(Line::class), new CursorPagination($paginator->paginateByCursor($this->database->from(Line::class), new CursorPagination(itemsPerPage: 2))->next, 2))->items);
    }

    public function testNoManyToManyRelationRefersToACompositeKey(): void
    {
        $entity = new #[Entity] class {
            public int $id = 1;
            /** @var list<Setting> */
            #[LinkedBy(Setting::class, table: 'links', column: 'entity_id')]
            public array $settings;
        };
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('The primary key of Eyrie\Tests\Fixtures\Composite\Setting is composite, or a relation: a many-to-many relation cannot refer to it, map its table with an entity');
        $this->database->link($entity, static fn (object $e) => $e->settings, $this->database->from(Setting::class)->first() ?? self::fail());
    }

    public function testAKeyCannotBeNull(): void
    {
        $entity = new #[Entity] class {
            #[PrimaryKey]
            public ?int $number = null;
        };
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('$number cannot be in a primary key');
        Metadata::for($entity::class);
    }

    private function migrations(): Migrations
    {
        return new Migrations($this->database, sys_get_temp_dir().'/none', [__DIR__.'/Fixtures/Composite']);
    }
}
