<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Bridge\Ostrel\QueryFilter;
use Eyrie\Bridge\Ostrel\QueryPaginator;
use Eyrie\Database;
use Eyrie\Query;
use Eyrie\Schema\Migrations;
use Eyrie\Tests\Fixtures\Several\Address;
use Eyrie\Tests\Fixtures\Several\Client;
use Eyrie\Tests\Fixtures\Several\Currency;
use Eyrie\Tests\Fixtures\Several\Invoice;
use Eyrie\Tests\Fixtures\Several\InvoiceView;
use Eyrie\Tests\Fixtures\Several\Money;
use Eyrie\Tests\Fixtures\Several\Node;
use Eyrie\Tests\Fixtures\Several\Payment;
use Eyrie\Tests\Fixtures\Several\Price;
use Eyrie\Tests\Fixtures\Several\Reminder;
use Eyrie\Tests\Fixtures\Several\Tenant;
use Eyrie\Tests\Fixtures\StatementLog;
use Ostrel\Bridge\Doctrine\FilterBy;
use Ostrel\Bridge\Doctrine\FilterOperator;
use Ostrel\Pagination\CursorPagination;
use Ostrel\Sorting\Sort;
use PHPUnit\Framework\Attributes\DataProvider;

/** Value objects of several columns and relations to composite keys, on the tables that the migrations create. */
final class SeveralColumnsIntegrationTest extends TestCase
{
    private Database $database;
    /** @var array<int, Invoice> by number */
    private array $invoices;
    private Tenant $acme;

    protected function setUp(): void
    {
        $this->database = self::database(seeded: false);
        $this->database->pdo->beginTransaction();
        self::isPostgres() && $this->database->pdo->exec('CREATE SCHEMA several; SET LOCAL search_path TO several, public');
        self::isMysql() ? self::tables($this->database, __DIR__.'/Fixtures/Several') : $this->database->pdo->exec(implode("\n", $this->migrations()->check()));

        $this->acme = new Tenant('Acme');
        $other = new Tenant('Umbrella');
        $paris = new Address('1 rue de Rivoli', 'Paris', '75001');
        $ada = new Client($this->acme, 'ada', $paris);
        $alan = new Client($this->acme, 'alan');
        $this->invoices = [
            1 => new Invoice($this->acme, 1, new Money(100), $paris, null, new Price(new Money(80), new Money(20)), $ada),
            2 => new Invoice($this->acme, 2, new Money(250, Currency::Pound), new Address('221B Baker Street', 'London'), $paris, new Price(new Money(250, Currency::Pound)), $alan),
            3 => new Invoice($this->acme, 3, new Money(100), new Address('1 rue de Rivoli', 'Paris', '75001'), new Address('1 rue de Rivoli', 'Paris'), null, $ada),
            4 => new Invoice($other, 4, new Money(40), new Address('5 via Roma', 'Roma'), new Address('5 via Roma', 'Roma')),
        ];
        // the wrong order on purpose: what an entity refers to is inserted first
        $this->database->insert(
            new Reminder($this->invoices[2], 'late'),
            new Payment($this->invoices[1], new Money(60)), new Payment($this->invoices[1], new Money(40)), new Payment($this->invoices[4], new Money(10)),
            ...array_values($this->invoices), ...[$ada, $alan, $this->acme, $other],
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->pdo->rollBack();
        }
    }

    public function testTheMigrationsDescribeEveryColumn(): void
    {
        self::assertSame([], $this->migrations()->check(), 'PostgreSQL describes the tables as the entities do');
        self::needsPostgres('the rest reads its catalog');
        self::assertSame([
            ['version', 'bigint', true], ['tenant_id', 'bigint', true], ['number', 'bigint', true],
            ['total_amount', 'bigint', true], ['total_currency', 'text', true],
            ['billing_street', 'text', true], ['billing_city', 'text', true], ['billing_zip', 'character varying(10)', false],
            ['shipping_street', 'text', false], ['shipping_city', 'text', false], ['shipping_zip', 'character varying(10)', false],
            ['net_amount', 'bigint', false], ['net_currency', 'text', false], ['vat_amount', 'bigint', false], ['vat_currency', 'text', false],
            ['client_code', 'text', false],
        ], $this->database->fetchAll("SELECT attname, format_type(atttypid, atttypmod), attnotnull FROM pg_attribute WHERE attrelid = 'invoices'::regclass AND attnum > 0 ORDER BY attnum", []));
        self::assertSame([
            ['FOREIGN KEY (invoice_tenant_id, invoice_number) REFERENCES invoices(tenant_id, number)'],
            ['FOREIGN KEY (invoice_tenant_id, invoice_number) REFERENCES invoices(tenant_id, number)'],
            ['FOREIGN KEY (next_id) REFERENCES nodes(id)'],
            ['FOREIGN KEY (tenant_id) REFERENCES tenants(id)'],
            ['FOREIGN KEY (tenant_id) REFERENCES tenants(id)'],
            ['FOREIGN KEY (tenant_id, client_code) REFERENCES clients(tenant_id, code)'],
        ], $this->database->fetchAll("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE contype = 'f' AND connamespace = 'several'::regnamespace ORDER BY 1", []));
        self::assertSame([['billing_city, number'], ['tenant_id, client_code'], ['tenant_id, number']], $this->database->fetchAll("SELECT substring(indexdef from '\\((.*)\\)') FROM pg_indexes WHERE tablename = 'invoices' ORDER BY 1", []));
    }

    public function testEntitiesAreReadAsTheyWereWritten(): void
    {
        $loaded = $this->database->from(Invoice::class)->orderBy(static fn (Invoice $i) => $i->number)->include(static fn (Invoice $i) => [$i->client, $i->tenant])->toList();

        foreach (array_values($this->invoices) as $i => $invoice) {
            foreach (['total', 'billing', 'shipping', 'price', 'tenant', 'version'] as $property) {
                self::assertEquals($invoice->$property, $loaded[$i]->$property, "$property of {$invoice->number}");
            }
        }
        self::assertEquals($this->invoices[1]->client?->address, $loaded[0]->client?->address);
        self::assertSame(['1 rue de Rivoli, Paris', null, null], [$loaded[0]->billing->label, $loaded[0]->shipping, $loaded[1]->price?->vat]);
    }

    public function testAnEntityIsInsertedAfterTheOnesItRefersTo(): void
    {
        $log = new StatementLog();
        $database = new Database($this->database->pdo, self::cacheDir(), logger: $log);
        [$one, $two] = [new Tenant('One'), new Tenant('Two')];
        [$first, $second] = [new Invoice($one, 1, new Money(1), new Address('a', 'b')), new Invoice($two, 2, new Money(2), new Address('a', 'b'), client: $client = new Client($two, 'ken'))];
        $payments = [new Payment($second, new Money(1)), new Payment($first, new Money(2)), new Payment($second, new Money(3))];
        $database->insert(...$payments, ...[$first, $one, $second, $client, $two, $one]);

        $tables = array_map(static fn (string $sql) => explode('"', $sql)[1], $log->statements);
        self::assertSame(['tenants', 'clients', 'invoices', 'payments'], self::isSqlite() ? array_values(array_unique($tables)) : $tables, 'one statement for each class, whatever the order');
        self::assertSame([1, 2, 3], $database->from(Payment::class)->where(static fn (Payment $p) => \in_array($p->invoice, [$first, $second], true))->orderBy(static fn (Payment $p) => $p->id)->select(static fn (Payment $p) => $p->amount->amount)->toList(), 'in the order of the arguments');

        $payments = $database->from(Payment::class)->where(static fn (Payment $p) => \in_array($p->invoice, [$first, $second], true))->toList(); // without their invoice
        $log->statements = [];
        $database->delete($one, $two, $client, $first, $second, ...$payments);
        self::assertSame(['payments', 'payments', 'payments', 'invoices', 'invoices', 'clients', 'tenants', 'tenants'], array_map(static fn (string $sql) => explode('"', $sql)[1], $log->statements));
    }

    /** @return iterable<string, array{\Closure(Invoice): mixed}> */
    public static function conditions(): iterable
    {
        $hundred = new Money(100);
        $rivoli = new Address('1 rue de Rivoli', 'Paris', '75001');
        $null = null;
        $prices = [new Money(40), new Money(250, Currency::Pound), new Money(250)];

        yield 'a property' => [static fn (Invoice $i) => $i->total->amount >= 100 && Currency::Euro === $i->total->currency];
        yield 'a property of a nullable object' => [static fn (Invoice $i) => 'Paris' === $i->shipping?->city];
        yield 'its negation' => [static fn (Invoice $i) => 'Paris' !== $i->shipping?->city];
        yield 'a nested object' => [static fn (Invoice $i) => ($i->price?->vat->amount ?? 0) > 10];
        yield 'an object' => [static fn (Invoice $i) => $i->total == $hundred];
        yield 'an object on the left' => [static fn (Invoice $i) => $hundred == $i->total];
        yield 'another object' => [static fn (Invoice $i) => $i->total != $hundred];
        yield 'not an object' => [static fn (Invoice $i) => !($i->total == $hundred)];
        yield 'a nullable object' => [static fn (Invoice $i) => $i->shipping == $rivoli];
        yield 'another nullable object' => [static fn (Invoice $i) => $i->shipping != $rivoli];
        yield 'not a nullable object' => [static fn (Invoice $i) => !($i->shipping == $rivoli)];
        yield 'no object' => [static fn (Invoice $i) => null === $i->shipping];
        yield 'some object' => [static fn (Invoice $i) => null !== $i->shipping];
        yield 'a captured null' => [static fn (Invoice $i) => $i->shipping == $null];
        yield 'not a captured null' => [static fn (Invoice $i) => $i->shipping != $null];
        yield 'an object computed in PHP' => [static fn (Invoice $i) => $i->total == new Money(250, Currency::Pound)];
        yield 'two objects of the entity' => [static fn (Invoice $i) => $i->billing == $i->shipping];
        yield 'two different objects of the entity' => [static fn (Invoice $i) => $i->billing != $i->shipping];
        yield 'a nested object compared' => [static fn (Invoice $i) => $i->price?->net == new Money(80)];
        yield 'no nested object' => [static fn (Invoice $i) => null === $i->price?->vat];
        yield 'an object of a list' => [static fn (Invoice $i) => array_any($prices, static fn (Money $m) => $i->total == $m)];
        yield 'an object of a related entity' => [static fn (Invoice $i) => 'Paris' === $i->client?->address?->city];
        yield 'no object of a related entity' => [static fn (Invoice $i) => null === $i->client?->address];
        yield 'a part of a composite key' => [static fn (Invoice $i) => 'ada' === $i->client?->code];
        yield 'no relation, which shares a column' => [static fn (Invoice $i) => null === $i->client];
        yield 'through a relation to a composite key' => [static fn (Invoice $i) => 'Acme' === $i->client?->tenant->name];
        yield 'a collection' => [static fn (Invoice $i) => array_any($i->payments, static fn (Payment $p) => $p->amount->amount > 50)];
        yield 'the size of a collection' => [static fn (Invoice $i) => 2 === \count($i->payments)];
        yield 'one-to-one' => [static fn (Invoice $i) => null === $i->reminder];
        yield 'through a one-to-one' => [static fn (Invoice $i) => 'late' === $i->reminder?->text];
    }

    /** @param \Closure(Invoice): mixed $condition */
    #[DataProvider('conditions')]
    public function testConditionsGiveTheSameResultInPhp(\Closure $condition): void
    {
        $invoices = $this->database->from(Invoice::class)->orderBy(static fn (Invoice $i) => $i->number);
        $loaded = $invoices->include(static fn (Invoice $i) => [$i->client?->tenant, $i->payments, $i->reminder])->toList();

        $expected = array_values(array_map(static fn (Invoice $i) => $i->number, array_filter($loaded, static fn (Invoice $i) => true === $condition($i))));
        self::assertLessThan(4, \count($expected), 'the condition filters');
        self::assertSame($expected, array_map(static fn (Invoice $i) => $i->number, $invoices->where($condition)->toList()));
        self::assertSame(array_map($condition, $loaded), $invoices->select($condition)->toList(), 'as a value');
    }

    public function testProjections(): void
    {
        $invoices = $this->database->from(Invoice::class)->orderBy(static fn (Invoice $i) => $i->number);

        self::assertEquals([new Money(100), new Money(250, Currency::Pound), new Money(100), new Money(40)], $invoices->select(static fn (Invoice $i) => $i->total)->toList());
        self::assertEquals([new Money(40), new Money(100), new Money(250, Currency::Pound)], $this->database->from(Invoice::class)->select(static fn (Invoice $i) => $i->total)->distinct()->orderBy(static fn (Invoice $i) => $i->total->amount)->toList());
        self::assertEquals(
            array_map(static fn (Invoice $i) => new InvoiceView($i->number, $i->total, $i->shipping), array_values($this->invoices)),
            $invoices->select(static fn (Invoice $i) => new InvoiceView($i->number, $i->total, $i->shipping))->toList(),
        );
        self::assertEquals(['address' => $this->invoices[1]->client?->address, 'total' => new Money(100)], $invoices->select(static fn (Invoice $i) => ['address' => $i->client?->address, 'total' => $i->total])->first());
        self::assertSame([100, 250, 100, 40], $invoices->select(static fn (Invoice $i) => $i->total->amount)->toList());
        self::assertSame(490, $invoices->sum(static fn (Invoice $i) => $i->total->amount));
        self::assertSame([[Currency::Euro, 240], [Currency::Pound, 250]], $this->database->from(Invoice::class)->groupBy(
            static fn (Invoice $i) => $i->total->currency,
            static fn (Currency $currency, array $invoices) => [$currency, array_sum(array_map(static fn (Invoice $i) => $i->total->amount, $invoices))],
        )->orderBy(static fn (array $row) => $row[1])->toList());
    }

    public function testWrites(): void
    {
        $invoice = $this->invoices[1];
        $changes = $this->database->track($invoice);
        $invoice->total = new Money(100, Currency::Pound);
        $invoice->shipping = new Address('10 Downing Street', 'London');
        $invoice->price = null;
        self::assertSame(1, $changes->save());
        self::assertSame(0, $changes->save());
        $loaded = $this->database->from(Invoice::class)->where(static fn (Invoice $i) => 1 === $i->number)->first() ?? self::fail();
        self::assertEquals([new Money(100, Currency::Pound), new Address('10 Downing Street', 'London'), null, 2], [$loaded->total, $loaded->shipping, $loaded->price, $loaded->version]);

        $invoice->client = null;
        $this->database->update($invoice);
        self::assertSame([[$this->acme->id, null]], $this->database->fetchAll('SELECT tenant_id, client_code FROM invoices WHERE number = 1', []), 'the shared column keeps its value');
    }

    public function testSetBasedUpdates(): void
    {
        $euros = $this->database->from(Invoice::class)->where(static fn (Invoice $i) => Currency::Euro === $i->total->currency);
        $first = $this->database->from(Invoice::class)->where(static fn (Invoice $i) => 1 === $i->number);

        self::assertSame(3, $euros->update(static fn (Invoice $i) => ['total' => new Money($i->total->amount * 2, $i->total->currency)]));
        self::assertEquals(new Money(200), $first->select(static fn (Invoice $i) => $i->total)->first());

        $pounds = new Money(5, Currency::Pound);
        self::assertSame(1, $first->update(static fn (Invoice $i) => ['total' => $pounds, 'shipping' => $i->billing, 'price' => new Price(new Money(currency: $i->total->currency, amount: 1), null)]));
        self::assertEquals([$pounds, $this->invoices[1]->billing, new Price(new Money(1))], $first->select(static fn (Invoice $i) => [$i->total, $i->shipping, $i->price])->first());

        $alan = $this->invoices[2]->client;
        $none = null;
        self::assertSame(1, $first->update(static fn (Invoice $i) => ['shipping' => null, 'price' => $none, 'client' => $alan]));
        self::assertEquals([null, null, 'alan'], $first->select(static fn (Invoice $i) => [$i->shipping, $i->price, $i->client?->code])->first());
    }

    public function testRelationsToACompositeKey(): void
    {
        $payments = $this->database->from(Payment::class)->orderBy(static fn (Payment $p) => $p->id);
        $invoice = $this->invoices[1];
        /** @var list<Invoice> $none */
        $none = [];
        $some = [$invoice, $this->database->reference(Invoice::class, ['tenant' => $this->invoices[4]->tenant, 'number' => 4])];

        self::assertSame([60, 40], $payments->where(static fn (Payment $p) => $p->invoice === $invoice)->select(static fn (Payment $p) => $p->amount->amount)->toList());
        self::assertSame([10], $payments->where(static fn (Payment $p) => $p->invoice !== $invoice)->select(static fn (Payment $p) => $p->amount->amount)->toList());
        self::assertSame(3, $payments->where(static fn (Payment $p) => \in_array($p->invoice, $some, true))->count());
        self::assertSame(1, $payments->where(static fn (Payment $p) => !\in_array($p->invoice, [$invoice], true))->count());
        self::assertSame(0, $payments->where(static fn (Payment $p) => \in_array($p->invoice, $none, true))->count());
        self::assertSame(2, $payments->where(fn (Payment $p) => \in_array($p->invoice, $this->database->from(Invoice::class)->where(static fn (Invoice $i) => 100 === $i->total->amount)->toList(), true))->count());
        self::assertSame(2, $payments->where(fn (Payment $p) => $p->invoice->tenant === $this->acme)->count());

        $loaded = $payments->include(static fn (Payment $p) => $p->invoice->client)->toList();
        self::assertSame(['ada', 'ada', null], array_map(static fn (Payment $p) => $p->invoice->client?->code, $loaded));
        $reminder = $this->database->from(Reminder::class)->first() ?? self::fail();
        self::assertSame([2, $this->acme->id], [$reminder->invoice->number, $reminder->invoice->tenant->id], 'the key is known without include()');
        $reminder->text = 'very late';
        $this->database->update($reminder);
        self::assertSame(1, $this->database->from(Reminder::class)->where(static fn (Reminder $r) => 'very late' === $r->text)->count());

        $clients = [null, $this->invoices[2]->client];
        self::assertSame([2, 4], $this->database->from(Invoice::class)->where(static fn (Invoice $i) => \in_array($i->client, $clients, true))->orderBy(static fn (Invoice $i) => $i->number)->select(static fn (Invoice $i) => $i->number)->toList());
    }

    public function testTheKeyOfARelationIsReadWithoutAJoin(): void
    {
        $acme = $this->acme->id;
        [$sql] = $this->database->from(Payment::class)->where(static fn (Payment $p) => $p->invoice->tenant->id === $acme && 1 === $p->invoice->number)->toSql();
        self::assertStringEndsWith('FROM "payments" t0 WHERE ((t0."invoice_tenant_id" = ?) AND (1 = t0."invoice_number"))', $sql);

        [$sql] = $this->database->from(Payment::class)->where(static fn (Payment $p) => 'Acme' === $p->invoice->tenant->name)->toSql();
        self::assertStringEndsWith('LEFT JOIN "invoices" "t0.invoice" ON "t0.invoice"."tenant_id" = t0."invoice_tenant_id" AND "t0.invoice"."number" = t0."invoice_number" LEFT JOIN "tenants" "t0.invoice.tenant" ON "t0.invoice.tenant"."id" = "t0.invoice"."tenant_id" WHERE ("t0.invoice.tenant"."name" = \'Acme\')', str_replace('?', "'Acme'", $sql));
    }

    /** @return array<string, array{string}> */
    public static function refusedQueries(): array
    {
        return array_map(static fn (string $message) => [$message], [
            'an order' => 'Invoice::$total has several columns: use one of its properties',
            'a comparison' => 'Invoice::$price->net has several columns',
            'a list' => 'use array_any($values, fn(...) => ... == ...)',
            'a group' => 'A value object of several columns cannot be the key of groupBy(): use its properties',
            'an aggregate' => 'A value object of several columns cannot be aggregated',
            'another class' => 'A value object is compared with one of the same class',
            'another object' => 'Invoice::$total is a Eyrie\Tests\Fixtures\Several\Money, Eyrie\Tests\Fixtures\Several\Tenant given',
            'a key of one column' => 'has several columns: give an entity, or a reference(), instead of int',
            'a part of a new object' => 'update() needs new Money() with every argument, and parameters that have the names of its properties: amount, currency',
            'a new object of another class' => 'update() needs new Money()',
            'a value instead of an object' => 'update() needs an object for',
            'another property' => 'it has other columns',
            'a new object in a condition' => 'Expression cannot be translated to SQL',
        ]);
    }

    #[DataProvider('refusedQueries')]
    public function testRefusedQueries(string $message): void
    {
        $money = new Money(1);
        $query = $this->database->from(Invoice::class);

        $this->expectExceptionMessage($message);
        match ($this->dataName()) {
            'an order' => $query->orderBy(static fn (Invoice $i) => $i->total)->toSql(),
            'a comparison' => $query->where(static fn (Invoice $i) => $i->price?->net > $money)->toSql(),
            'a list' => $query->where(static fn (Invoice $i) => \in_array($i->total, [$money], false))->toSql(),
            'a group' => $query->groupBy(static fn (Invoice $i) => $i->total, static fn (Money $total, array $invoices) => \count($invoices))->toList(),
            'an aggregate' => $query->max(static fn (Invoice $i) => $i->total),
            'another class' => $query->where(static fn (Invoice $i) => $i->total == $i->billing)->toSql(),
            'another object' => $query->where(static fn (Invoice $i) => $i->total == new Tenant('a'))->toSql(),
            'a key of one column' => $query->wherePath('client', '=', 5)->toSql(),
            'a part of a new object' => $query->update(static fn (Invoice $i) => ['total' => new Money($i->total->amount * 2)]),
            'a new object of another class' => $query->update(static fn (Invoice $i) => ['total' => new Price($i->total)]),
            'a value instead of an object' => $query->update(static fn (Invoice $i) => ['total' => $i->number]),
            'another property' => $query->update(static fn (Invoice $i) => ['total' => $i->billing]),
            'a new object in a condition' => $query->where(static fn (Invoice $i) => $i->total == new Money($i->number))->toSql(),
            default => self::fail('Unknown case'),
        };
    }

    public function testEntitiesThatReferToEachOther(): void
    {
        self::isMysql() && self::markTestSkipped('MySQL checks each row at once');
        $this->database->pdo->exec(self::isSqlite() ? 'PRAGMA defer_foreign_keys = ON' : 'ALTER TABLE nodes ALTER CONSTRAINT nodes_next_id_fkey DEFERRABLE INITIALLY DEFERRED');
        $last = new Node('last');
        $this->database->insert($first = new Node('first', $middle = new Node('middle', $last)), $middle, $last);
        self::assertSame(['last', 'middle', 'first'], $this->database->from(Node::class)->orderBy(static fn (Node $n) => $n->id)->select(static fn (Node $n) => $n->name)->toList());

        // when the keys are known, the database decides
        [$one, $two] = [new Node('one', null, 101), new Node('two', null, 102)];
        [$one->next, $two->next] = [$two, $one];
        $this->database->insert($one, $two);
        self::assertSame([101, 102], $this->database->from(Node::class)->where(static fn (Node $n) => $n->next === $one || $n->next === $two)->orderBy(static fn (Node $n) => $n->id)->select(static fn (Node $n) => $n->id)->toList());

        $last = new Node('last');
        $last->next = $first = new Node('first', $last);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Node refer to each other: insert one of them without the other, then update it');
        $this->database->insert($first, $last);
    }

    public function testPathsAndFiltersOfAClient(): void
    {
        $invoices = $this->database->from(Invoice::class);
        $numbers = static fn (Query $query): array => array_map(static fn (object $i) => $i instanceof Invoice ? $i->number : null, $query->toList());
        self::assertSame([2, 1, 3], $numbers($invoices->wherePath('total.amount', '>', 50)->orderByPath('total.amount', \SortDirection::Descending)->orderByPath('number')));
        self::assertSame([1, 3], $numbers($invoices->wherePath('total', '=', new Money(100))->orderByPath('number')));
        self::assertSame([4], $numbers($invoices->wherePath('client', '=', null)));

        $filter = new InvoiceFilter(new Money(100), 'PARIS');
        self::assertSame([1, 3], $numbers(new QueryFilter()->apply($invoices, $filter)->orderByPath('number')));

        $paginator = new QueryPaginator();
        $first = $paginator->paginateByCursor($invoices, new CursorPagination(itemsPerPage: 3), Sort::fromString('total.amount', ['total.amount']));
        self::assertSame([4, 1, 3], array_map(static fn (Invoice $i) => $i->number, $first->items), 'then by the whole key');
        self::assertSame([2], array_map(static fn (Invoice $i) => $i->number, $paginator->paginateByCursor($invoices, new CursorPagination($first->next, 3), Sort::fromString('total.amount', ['total.amount']))->items));
    }

    public function testTwoPropertiesCannotGiveDifferentValuesToAColumn(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Invoice::$client gives '.$this->acme->id.' to the column "tenant_id", and another property '.$this->invoices[4]->tenant->id);
        $this->database->insert(new Invoice($this->invoices[4]->tenant, 5, new Money(1), new Address('a', 'b'), client: $this->invoices[1]->client));
    }

    public function testAPartOfAnObjectCannotBeMissing(): void
    {
        $this->database->pdo->exec('UPDATE invoices SET shipping_street = NULL WHERE number = 2');
        $this->expectExceptionMessage('Invoice::$shipping: a part of the Eyrie\Tests\Fixtures\Several\Address is missing');
        $this->database->from(Invoice::class)->toList();
    }

    private function migrations(): Migrations
    {
        return new Migrations($this->database, sys_get_temp_dir().'/none', [__DIR__.'/Fixtures/Several']);
    }
}

final class InvoiceFilter
{
    public function __construct(
        public ?Money $total = null,
        #[FilterBy(FilterOperator::StartsWith, field: 'billing.city')]
        public ?string $city = null,
    ) {
    }
}
