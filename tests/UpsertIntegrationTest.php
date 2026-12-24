<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Tests\Fixtures\Upsert\Listing;
use Eyrie\Tests\Fixtures\Upsert\Price;
use Eyrie\Tests\Fixtures\Upsert\Product;
use Eyrie\Tests\Fixtures\Upsert\Stamp;
use Eyrie\Tests\Fixtures\UpsertPartial\Member;

/** upsert() and insertMissing(), on the four databases. Each test runs in a transaction rolled back afterwards. */
final class UpsertIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database(seeded: false);
        $this->database->pdo->beginTransaction();
        self::tables($this->database, __DIR__.'/Fixtures/Upsert');
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->pdo->inTransaction()) {
            $this->database->pdo->rollBack();
        }
    }

    public function testUpsertInsertsTheNewRowsAndUpdatesTheOthers(): void
    {
        $this->database->insert($pen = new Product('PEN', 'Pen', 5));

        $again = new Product('PEN', 'Blue pen', 7);
        $ink = new Product('INK', 'Ink', 3);
        $this->database->upsert(static fn (Product $p) => $p->sku, $again, $ink);

        self::assertSame($pen->id, $again->id);
        self::assertNotSame($pen->id, $ink->id);
        self::assertSame(['BLUE PEN', 'INK'], [$again->label, $ink->label]);
        self::assertSame([['INK', 'Ink', 3], ['PEN', 'Blue pen', 7]], $this->products());
    }

    public function testUpsertKeepsThePrimaryKeyOfTheRow(): void
    {
        $this->database->insert($pen = new Product('PEN', 'Pen'));

        $given = new Product('PEN', 'Pen');
        $given->id = $pen->id + 100;
        if (self::isMysql()) {
            $this->expectExceptionMessage(Product::class.' has another unique key (id)'); // the given id could match another row
        }
        $this->database->upsert(static fn (Product $p) => $p->sku, $given);

        self::assertSame($pen->id, $given->id);
        self::assertCount(1, $this->products());
    }

    public function testUninitializedPropertiesKeepTheirValue(): void
    {
        $pen = new Product('PEN', 'Pen');
        $pen->note = 'Blue ink';
        $this->database->insert($pen);

        $renamed = new Product('PEN', 'Red pen');
        unset($renamed->note); // the column accepts null: the row inserted otherwise would be refused
        $this->database->upsert(static fn (Product $p) => $p->sku, $renamed);

        self::assertSame([['Red pen', 'Blue ink']], $this->database->fetchAll('SELECT name, note FROM upsert_products', []));
    }

    public function testKeyWithARelation(): void
    {
        $this->database->insert($pen = new Product('PEN', 'Pen'));
        $this->database->insert(new Price($pen, 'EUR', 100));

        $this->database->upsert(static fn (Price $p) => [$p->product, $p->currency], $eur = new Price($pen, 'EUR', 120), new Price($pen, 'USD', 130));

        self::assertSame([['EUR', 120], ['USD', 130]], $this->database->fetchAll('SELECT currency, amount FROM upsert_prices ORDER BY currency', []));
        self::assertSame(1, \count($this->database->from(Price::class)->where(static fn (Price $p) => $p->id === $eur->id)->toList()));
    }

    public function testInsertMissingLeavesTheExistingRowsUnchanged(): void
    {
        $this->database->insert($pen = new Product('PEN', 'Pen', 5));

        $again = new Product('PEN', 'Other name', 9);
        $this->database->insertMissing(static fn (Product $p) => $p->sku, $again, $ink = new Product('INK', 'Ink'));

        self::assertSame($pen->id, $again->id);
        self::assertGreaterThan(0, $ink->id);
        self::assertSame([['INK', 'Ink', 0], ['PEN', 'Pen', 5]], $this->products());
    }

    public function testManyEntitiesInSeveralStatements(): void
    {
        $this->database->insert(...array_map(static fn (int $i) => new Product("P$i", 'Old'), range(1, 50)));

        $products = array_map(static fn (int $i) => new Product("P$i", 'New', $i), range(1, 100));
        $this->database->upsert(static fn (Product $p) => $p->sku, ...$products);

        self::assertSame(100, $this->database->from(Product::class)->where(static fn (Product $p) => 'New' === $p->name)->count());
        self::assertCount(100, array_unique(array_map(static fn (Product $p) => $p->id, $products)));
    }

    public function testPartialUniqueIndex(): void
    {
        if (self::isMysql()) {
            self::markTestSkipped('MySQL and MariaDB have no partial index');
        }
        self::tables($this->database, __DIR__.'/Fixtures/UpsertPartial');
        $this->database->insert(new Member('ada@example.com', 'Ada', new \DateTimeImmutable('2026-01-01')), $current = new Member('ada@example.com', 'Ada'));

        $this->database->upsert(static fn (Member $m) => $m->email, $renamed = new Member('ada@example.com', 'Ada L.'));

        self::assertSame($current->id, $renamed->id);
        self::assertSame([['Ada'], ['Ada L.']], $this->database->fetchAll('SELECT name FROM upsert_members ORDER BY id', []));
    }

    public function testTheKeyMustBeUnique(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('$name is neither the primary key nor a #[Unique] of '.Product::class);
        $this->database->upsert(static fn (Product $p) => $p->name, new Product('PEN', 'Pen'));
    }

    public function testSameKeyTwiceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('have the same key ["PEN"]');
        $this->database->upsert(static fn (Product $p) => $p->sku, new Product('PEN', 'Pen'), new Product('PEN', 'Other'));
    }

    public function testVersionIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Stamp::class.' has a #[Version]');
        $this->database->upsert(static fn (Stamp $s) => $s->code, new Stamp('A'));
    }

    public function testAnotherUniqueKeyIsRefusedByMysql(): void
    {
        $listing = new Listing('A', 'a');
        if (!self::isMysql()) {
            $this->database->upsert(static fn (Listing $l) => $l->code, $listing);
            self::assertGreaterThan(0, $listing->id);

            return;
        }
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Listing::class.' has another unique key (slug)');
        $this->database->upsert(static fn (Listing $l) => $l->code, $listing);
    }

    /** @return list<list<int|float|string|bool|null>> */
    private function products(): array
    {
        return $this->database->fetchAll('SELECT sku, name, stock FROM upsert_products ORDER BY sku', []);
    }
}
