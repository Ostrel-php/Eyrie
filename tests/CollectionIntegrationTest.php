<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Exception\MappingException;
use Eyrie\Mapping\Metadata;
use Eyrie\Schema\EntitySchema;
use Eyrie\Tests\Fixtures\Collections\Length;
use Eyrie\Tests\Fixtures\Collections\Mood;
use Eyrie\Tests\Fixtures\Collections\Playlist;
use Eyrie\Tests\Fixtures\Collections\Track;
use Eyrie\Tests\Fixtures\Collections\TrackKind;
use Eyrie\Tests\Fixtures\CollectionsInvalid\Album;
use Eyrie\Tests\Fixtures\CollectionsInvalid\Single;
use Eyrie\Tests\Fixtures\CollectionsInvalid\Unsorted;
use PHPUnit\Framework\Attributes\DataProvider;

/** orderBy and indexBy of #[ReferencedBy] and #[LinkedBy] (ADR 0031). Each test runs in a transaction rolled back afterwards. */
final class CollectionIntegrationTest extends TestCase
{
    private Database $database;

    protected function setUp(): void
    {
        $this->database = self::database(seeded: false);
        $this->database->pdo->beginTransaction();
        self::tables($this->database, __DIR__.'/Fixtures/Collections');
        $mix = new Playlist('mix');
        $this->database->insert($mix, new Playlist('empty'));
        $this->database->insert(
            new Track($mix, 3, 'Gamma', 'c', TrackKind::Song, 'rock', new Length(300)),
            new Track($mix, 1, 'Alpha', 'a', TrackKind::Podcast, length: new Length(180)),
            new Track($mix, 2, 'Beta', 'b', TrackKind::Song, 'jazz', new Length(120)),
            new Track($mix, 4, 'Delta', 'd', TrackKind::Song, 'rock', new Length(60)),
        );
        $this->database->insert($calm = new Mood('calm'), $loud = new Mood('loud'), $happy = new Mood('happy'));
        $this->database->link($mix, static fn (Playlist $p) => $p->moods, $calm, $loud, $happy);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->pdo->inTransaction()) {
            $this->database->pdo->rollBack();
        }
        unset($this->database); // closes the connection: PHPUnit keeps the test
    }

    public function testACollectionFollowsItsOrder(): void
    {
        $mix = $this->playlist(static fn (Playlist $p) => $p->tracks);

        self::assertSame(['Alpha', 'Beta', 'Gamma', 'Delta'], array_column($mix->tracks, 'title'));
    }

    public function testNullsComeLastInAscendingOrderAndFirstInDescendingOrder(): void
    {
        $mix = $this->playlist(static fn (Playlist $p) => $p->byGenre);

        self::assertSame(['Alpha', 'Delta', 'Gamma', 'Beta'], array_column($mix->byGenre, 'title'));
    }

    public function testAnIncludeWithAFilterKeepsTheOrder(): void
    {
        $mix = $this->playlist(static fn (Playlist $p) => array_filter($p->tracks, static fn (Track $t) => $t->position > 1));

        self::assertSame(['Beta', 'Gamma', 'Delta'], array_column($mix->tracks, 'title'));
    }

    public function testACollectionIsIndexedByAProperty(): void
    {
        $mix = $this->playlist(static fn (Playlist $p) => $p->byCode);

        self::assertSame(['c', 'a', 'b', 'd'], array_keys($mix->byCode)); // without orderBy: by primary key
        self::assertSame('Gamma', $mix->byCode['c']->title);
    }

    public function testAnEmptyCollectionIsAnEmptyArray(): void
    {
        $empty = $this->database->from(Playlist::class)->where(static fn (Playlist $p) => 'empty' === $p->name)->include(static fn (Playlist $p) => [$p->byCode, $p->moods])->first() ?? self::fail();

        self::assertSame([], $empty->byCode);
        self::assertSame([], $empty->moods);
    }

    public function testAManyToManyCollectionIsOrderedAndIndexed(): void
    {
        $mix = $this->playlist(static fn (Playlist $p) => $p->moods);

        self::assertSame(['loud', 'happy', 'calm'], array_keys($mix->moods));
        self::assertSame('happy', $mix->moods['happy']->name);
    }

    public function testTwoEntitiesWithTheSameKeyThrow(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Playlist::class.'::$byKind is indexed by $kind, and two of its entities have the key \'song\'');
        $this->playlist(static fn (Playlist $p) => $p->byKind);
    }

    public function testThePrimaryKeyFollowsTheOrder(): void
    {
        $this->database->from(Track::class)->update(static fn (Track $t) => ['position' => 0]);

        self::assertSame(['Gamma', 'Alpha', 'Beta', 'Delta'], array_column($this->playlist(static fn (Playlist $p) => $p->tracks)->tracks, 'title'), 'the order of insertion');
    }

    public function testPropertiesOfAValueObject(): void
    {
        $mix = $this->playlist(static fn (Playlist $p) => $p->byLength);
        self::assertSame(['Delta', 'Beta', 'Alpha', 'Gamma'], array_column($mix->byLength, 'title'));
        self::assertSame([300, 180, 120, 60], array_keys($this->playlist(static fn (Playlist $p) => $p->bySeconds)->bySeconds));
    }

    public function testNullsComeLastInAscendingOrder(): void
    {
        self::assertSame(['Beta', 'Gamma', 'Delta', 'Alpha'], array_column($this->playlist(static fn (Playlist $p) => $p->byGenreAscending)->byGenreAscending, 'title'));
    }

    public function testAWrongOrderIsReportedBeforeAnyRowIsRead(): void
    {
        $errors = $this->database->warm([__DIR__.'/Fixtures/CollectionsInvalid/queries.php'])['errors'];
        self::assertCount(1, $errors);
        self::assertStringContainsString(Album::class.'::$byUnknown is ordered by '.Track::class.'::$rank', $errors[0]);

        $this->expectException(MappingException::class);
        EntitySchema::fromPaths([__DIR__.'/Fixtures/CollectionsInvalid/Album.php']);
    }

    public function testADirectionIsASortDirection(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(Unsorted::class.'::$tracks: orderBy gives a \SortDirection to each property');
        Metadata::for(Unsorted::class);
    }

    public function testQueriesReadAnIndexedCollection(): void
    {
        $count = $this->database->from(Playlist::class)->where(static fn (Playlist $p) => array_any($p->byCode, static fn (Track $t) => 'Beta' === $t->title))->count();

        self::assertSame(1, $count);
    }

    /** @return iterable<string, array{class-string, string, string}> */
    public static function invalid(): iterable
    {
        yield 'unknown property' => [Album::class, 'byUnknown', 'is ordered by '.Track::class.'::$rank, which is not a property stored in a column'];
        yield 'relation' => [Album::class, 'byRelation', 'is ordered by '.Track::class.'::$playlist, which is not a property stored in a column'];
        yield 'nullable key' => [Album::class, 'byNullable', 'is indexed by '.Track::class.'::$genre, which must be an int, a string or a backed enum that cannot be null'];
        yield 'entity key' => [Album::class, 'byEntity', 'is indexed by '.Track::class.'::$playlist, which is not a property stored in a column'];
    }

    /** @param class-string $class */
    #[DataProvider('invalid')]
    public function testAnInvalidOrderOrKeyIsRefused(string $class, string $property, string $message): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);
        Metadata::for($class)->checkCollection($property);
    }

    public function testASingleEntityRefusesAnOrder(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(Single::class.'::$track is a single entity: orderBy and indexBy are for a collection');
        Metadata::for(Single::class);
    }

    /** @param \Closure(Playlist): mixed $collection */
    private function playlist(\Closure $collection): Playlist
    {
        return $this->database->from(Playlist::class)->where(static fn (Playlist $p) => 'mix' === $p->name)->include($collection)->first() ?? self::fail();
    }
}
