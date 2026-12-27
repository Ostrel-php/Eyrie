<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document;

use Eyrie\Document\DocumentStore;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Tests\Document\Fixtures\Invoice;
use Eyrie\Tests\Document\Fixtures\InvoiceRepository;
use Eyrie\Tests\Document\Fixtures\RegionFilter;
use Eyrie\Tests\Document\Fixtures\Team;

/** What the tenant, the soft delete and the filters hide. */
final class VisibilityIntegrationTest extends DocumentTestCase
{
    private DocumentStore $store;
    private Team $owls;

    public static function setUpBeforeClass(): void
    {
        self::emptyDatabase();
    }

    protected function setUp(): void
    {
        self::emptyCollections('teams', 'invoices');
        $this->owls = new Team(1, 'Owls');
        $store = self::mongo();
        $store->insert($this->owls, new Team(2, 'Kites'));
        $this->store = $store->forTenant($this->owls);
        $this->store->insert(new Invoice(1, 'A', 'eu', 10), new Invoice(2, 'B', 'us', 20), new Invoice(3, 'C', 'eu', 30));
        $store->forTenant(2)->insert(new Invoice(4, 'A', 'eu', 40));
    }

    /** @return list<int> */
    private static function ids(DocumentStore $store): array
    {
        return array_column($store->from(Invoice::class)->orderBy(static fn (Invoice $i) => $i->id)->toList(), 'id');
    }

    private static function assertRefused(string $message, \Closure $work): void
    {
        try {
            $work();
        } catch (LogicException|InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }
        self::fail("Expected: $message");
    }

    public function testAQueryOnlySeesItsTenant(): void
    {
        self::assertSame([1, 2, 3], self::ids($this->store));
        self::assertSame([4], self::ids(self::mongo()->forTenant(2)));
        self::assertSame([1, 2, 3, 4], self::ids($this->store->allTenants()));
        self::assertSame(3, $this->store->from(Invoice::class)->count());
        self::assertSame(['eu' => 2, 'us' => 1], array_column($this->store->from(Invoice::class)->groupBy(static fn (Invoice $i) => $i->region, static fn (string $region, array $invoices) => ['region' => $region, 'n' => \count($invoices)])->toList(), 'n', 'region'));
        self::assertRefused('has a #[Tenant]: choose it with forTenant()', static fn () => self::mongo()->from(Invoice::class)->toList());
        self::assertSame(2, self::mongo()->from(Team::class)->count());
    }

    public function testAWriteOnlyChangesItsTenant(): void
    {
        $other = self::mongo()->forTenant(2)->from(Invoice::class)->first();
        self::assertNotNull($other);

        self::assertSame(3, $this->store->from(Invoice::class)->update(static fn (Invoice $i) => ['amount' => 0]));
        self::assertSame(40, self::mongo()->forTenant(2)->from(Invoice::class)->first()?->amount);
        $other->amount = 1;
        foreach ([fn () => $this->store->update($other), fn () => $this->store->delete($other), fn () => $this->store->softDelete($other)] as $write) {
            try {
                $write();
                self::fail('The document of another tenant was written');
            } catch (StaleEntityException) {
                self::assertNull($other->deletedAt);
            }
        }
        $other->team = new Team(2, 'Kites');
        self::assertRefused('belongs to another tenant', fn () => $this->store->update($other));
        self::assertRefused('belongs to another tenant', fn () => $this->store->insert($other));
        self::assertSame([1, 2, 3, 4], self::ids($this->store->allTenants()));

        $new = new Invoice(5, 'E');
        self::mongo()->forTenant(1)->insert($new);
        self::assertSame(1, $new->team->id);
        self::assertSame([1, 2, 3, 5], self::ids($this->store));
    }

    public function testTheKeyOfAnUpsertContainsTheTenant(): void
    {
        self::assertRefused('must contain its #[Tenant]', fn () => $this->store->upsert(static fn (Invoice $i) => $i->id, new Invoice(4, 'A')));

        $invoice = new Invoice(9, 'A', 'us');
        $this->store->upsert(static fn (Invoice $i) => [$i->team, $i->number], $invoice);
        self::assertSame(1, $invoice->id);
        self::assertSame([1, 2, 3, 4], self::ids($this->store->allTenants()));
    }

    public function testADeletedDocumentIsLeftOut(): void
    {
        $query = $this->store->from(Invoice::class);
        $invoice = $query->where(static fn (Invoice $i) => 2 === $i->id)->first();
        self::assertNotNull($invoice);
        $this->store->softDelete($invoice);

        self::assertNotNull($invoice->deletedAt);
        self::assertSame([1, 3], self::ids($this->store));
        self::assertSame([2], array_column($query->onlyDeleted()->toList(), 'id'));
        self::assertSame(3, $query->withDeleted()->count());
        self::assertSame(2, $query->where(static fn (Invoice $i) => $i->amount > 5)->softDelete());
        self::assertFalse($query->any());
        self::assertSame(0, $query->delete());

        $this->store->restore($invoice);
        self::assertSame([2], self::ids($this->store));
        self::assertSame(3, $query->withDeleted()->delete());
        self::assertRefused('has no #[SoftDelete]', fn () => $this->store->from(Team::class)->withDeleted());
        self::assertRefused('has no #[SoftDelete]', fn () => $this->store->softDelete($this->owls));
        self::assertRefused('has no #[SoftDelete]', fn () => $this->store->from(Team::class)->softDelete());
    }

    public function testAnUpsertRestoresADeletedDocument(): void
    {
        $this->store->from(Invoice::class)->softDelete();
        $key = static fn (Invoice $i) => [$i->team, $i->number];

        self::assertRefused('insertMissing() would leave a deleted document', fn () => $this->store->insertMissing($key, new Invoice(9, 'A')));
        $this->store->upsert($key, new Invoice(9, 'A'), new Invoice(10, 'Z'));
        self::assertSame([1, 10], self::ids($this->store));
    }

    public function testAFilterIsAddedToEveryQuery(): void
    {
        $eu = $this->store->filtered(new RegionFilter('eu'));

        self::assertSame([1, 3], self::ids($eu));
        self::assertSame([1, 2, 3], self::ids($this->store));
        self::assertSame([1, 2, 3], self::ids($eu->unfiltered(RegionFilter::class)));
        self::assertSame([], self::ids($eu->filtered(new RegionFilter('us'))));
        self::assertSame(2, $eu->from(Invoice::class)->update(static fn (Invoice $i) => ['amount' => 1]));
        self::assertSame([1, 3], array_column($this->store->from(Invoice::class)->where(static fn (Invoice $i) => \in_array($i, $eu->from(Invoice::class)->toList(), true))->orderBy(static fn (Invoice $i) => $i->id)->toList(), 'id'));
    }

    public function testIncludeLeavesOutWhatIsHidden(): void
    {
        [$a, $b, $c] = $this->store->from(Invoice::class)->orderBy(static fn (Invoice $i) => $i->id)->toList();
        $c->corrects = $b;
        $c->related = [$b, $a];
        $this->store->update($c);
        $load = static fn (DocumentStore $store): Invoice => $store->from(Invoice::class)->where(static fn (Invoice $i) => 3 === $i->id)->include(static fn (Invoice $i) => [$i->corrects, $i->related, $i->team])->first() ?? throw new \LogicException('Not found');

        $eu = $load($this->store->filtered(new RegionFilter('eu')));
        self::assertNull($eu->corrects);
        self::assertSame([1], array_column($eu->related, 'id'));
        $this->store->update($eu); // the hidden references are kept
        self::assertSame([2, 1], array_column($load($this->store)->related, 'id'));
        self::assertSame(2, $load($this->store)->corrects?->id);

        $this->store->softDelete($b);
        self::assertSame(2, $load($this->store)->corrects?->id, 'a single reference reads a deleted document, as a relation does');
        self::assertSame([1], array_column($load($this->store)->related, 'id'));
        self::assertSame('Owls', $load($this->store)->team->name);
    }

    public function testFindsByValues(): void
    {
        $invoices = new InvoiceRepository($this->store);

        self::assertSame('B', $invoices->find('2')?->number);
        self::assertNull($invoices->find(4));
        self::assertSame([3, 1], array_column($invoices->findBy(['region' => 'eu', 'team' => $this->owls], ['id' => 'DESC']), 'id'));
        self::assertSame([2], array_column($invoices->findBy(['id' => ['1', 2]], ['id' => 'ASC'], 1, 1), 'id'));
        self::assertSame('Owls', $invoices->findOneBy(['number' => 'A'], include: [static fn (Invoice $i) => $i->team])?->team->name);
        self::assertSame(1, $invoices->count(['region' => 'us']));
        self::assertCount(3, $invoices->findAll());
        self::assertRefused('"x" is not a value of', static fn () => $invoices->find('x'));
    }
}
