<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Tests\Fixtures\Native\Article;
use Eyrie\Tests\Fixtures\Native\Comment;
use Eyrie\Tests\Fixtures\Native\Shop;

/** #[SoftDelete] and #[Tenant] (ADR 0028). Each test runs in a transaction rolled back afterwards. */
final class NativeFilterIntegrationTest extends TestCase
{
    private Database $database;
    private Database $shopA;
    private Shop $a;
    private Shop $b;

    protected function setUp(): void
    {
        $this->database = self::database(seeded: false);
        $this->database->pdo->beginTransaction();
        self::tables($this->database, __DIR__.'/Fixtures/Native');
        $all = $this->database->allTenants();
        $all->insert($this->a = new Shop('A'), $this->b = new Shop('B'));
        foreach ([$this->a, $this->b] as $shop) {
            $db = $all->forTenant($shop);
            $db->insert($news = new Article('news', "News of {$shop->name}"), $old = new Article('old'));
            $db->insert(new Comment($news, 'First'), new Comment($news, 'Second'), new Comment($old, 'Third'));
        }
        $this->shopA = $this->database->forTenant($this->a);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->pdo->inTransaction()) {
            $this->database->pdo->rollBack();
        }
    }

    public function testATenantIsRequired(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Article::class.' has a #[Tenant]: choose it with forTenant()');
        $this->database->from(Article::class)->count();
    }

    public function testQueriesOnlySeeTheRowsOfTheTenant(): void
    {
        self::assertSame(['News of A', ''], array_column($this->shopA->from(Article::class)->orderBy(static fn (Article $a) => $a->id)->toList(), 'title'));
        self::assertSame(3, $this->shopA->from(Comment::class)->count());
        self::assertSame(4, $this->database->allTenants()->from(Article::class)->count());
        self::assertSame(6, $this->database->allTenants()->from(Comment::class)->count());
    }

    public function testCollectionsAndSubqueriesOnlySeeTheRowsOfTheTenant(): void
    {
        $articles = $this->shopA->from(Article::class)->include(static fn (Article $a) => $a->comments)->orderBy(static fn (Article $a) => $a->id)->toList();
        self::assertSame([['First', 'Second'], ['Third']], array_map(static fn (Article $a) => array_column($a->comments, 'body'), $articles));

        $counted = $this->shopA->from(Article::class)->where(static fn (Article $a) => 2 === \count($a->comments))->count();
        self::assertSame(1, $counted);
    }

    public function testJoinsHaveTheConditionOfTheTenant(): void
    {
        [$sql, $params] = $this->shopA->from(Comment::class)->where(static fn (Comment $c) => 'news' === $c->article->slug)->toSql();

        self::assertStringContainsString('"t0.article"."shop_id" = ?', $sql);
        self::assertSame(2, $this->shopA->from(Comment::class)->where(static fn (Comment $c) => 'news' === $c->article->slug)->count());
        self::assertContains($this->a->id, $params);
    }

    public function testInsertGivesTheTenant(): void
    {
        $news = $this->shopA->from(Article::class)->where(static fn (Article $a) => 'news' === $a->slug)->first() ?? self::fail();
        $this->shopA->insert($comment = new Comment($news, 'Fourth'));

        self::assertSame($this->a->id, $comment->shopId);
        self::assertSame(4, $this->shopA->from(Comment::class)->count());
    }

    public function testAnEntityOfAnotherTenantIsRefused(): void
    {
        $article = new Article('mine');
        $article->shop = $this->b;

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Article::class.' belongs to another tenant');
        $this->shopA->insert($article);
    }

    public function testTheRowOfAnotherTenantIsNotUpdated(): void
    {
        $theirs = $this->database->forTenant($this->b)->from(Article::class)->first() ?? self::fail();
        $theirs->title = 'Changed';

        $this->expectException(StaleEntityException::class);
        $this->shopA->update($theirs);
    }

    public function testTheRowOfAnotherTenantIsNotDeleted(): void
    {
        $theirs = $this->database->forTenant($this->b)->from(Comment::class)->first() ?? self::fail();
        $theirs->shopId = $this->a->id; // as if it was given by the client

        $this->expectException(StaleEntityException::class);
        $this->shopA->delete($theirs);
    }

    public function testTheKeyOfAnUpsertContainsTheTenant(): void
    {
        $this->shopA->upsert(static fn (Article $a) => [$a->shop, $a->slug], $news = new Article('news', 'Updated'));
        self::assertSame('Updated', $this->shopA->from(Article::class)->where(static fn (Article $a) => $a->id === $news->id)->first()?->title);
        self::assertSame(['News of B'], array_column($this->database->forTenant($this->b)->from(Article::class)->where(static fn (Article $a) => 'news' === $a->slug)->toList(), 'title'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must contain its #[Tenant]');
        $this->shopA->upsert(static fn (Article $a) => $a->id, $news);
    }

    public function testSoftDeletedRowsAreLeftOut(): void
    {
        $old = $this->shopA->from(Article::class)->where(static fn (Article $a) => 'old' === $a->slug)->first() ?? self::fail();
        $this->shopA->softDelete($old);

        self::assertNotNull($old->deletedAt);
        self::assertSame(['news'], array_column($this->shopA->from(Article::class)->toList(), 'slug'));
        self::assertSame(2, $this->shopA->from(Article::class)->withDeleted()->count());
        self::assertSame(['old'], array_column($this->shopA->from(Article::class)->onlyDeleted()->toList(), 'slug'));

        $this->shopA->restore($old);
        self::assertNull($old->deletedAt);
        self::assertSame(2, $this->shopA->from(Article::class)->count());
    }

    public function testSoftDeletedRowsAreLeftOutOfCollectionsAndSubqueries(): void
    {
        $this->shopA->from(Comment::class)->where(static fn (Comment $c) => 'Second' === $c->body)->softDelete();

        $news = $this->shopA->from(Article::class)->where(static fn (Article $a) => 'news' === $a->slug)->include(static fn (Article $a) => $a->comments)->first() ?? self::fail();
        self::assertSame(['First'], array_column($news->comments, 'body'));
        self::assertSame(0, $this->shopA->from(Article::class)->where(static fn (Article $a) => 2 === \count($a->comments))->count());
    }

    public function testAReferenceToASoftDeletedRowIsKept(): void
    {
        $this->shopA->from(Article::class)->where(static fn (Article $a) => 'old' === $a->slug)->softDelete();

        $third = $this->shopA->from(Comment::class)->where(static fn (Comment $c) => 'Third' === $c->body)->include(static fn (Comment $c) => $c->article)->first() ?? self::fail();
        self::assertSame('old', $third->article->slug);
        self::assertSame(1, $this->shopA->from(Comment::class)->where(static fn (Comment $c) => 'old' === $c->article->slug)->count());
    }

    public function testDeleteStillDeletes(): void
    {
        $old = $this->shopA->from(Article::class)->where(static fn (Article $a) => 'old' === $a->slug)->include(static fn (Article $a) => $a->comments)->first() ?? self::fail();
        $this->shopA->delete(...$old->comments);
        $this->shopA->delete($old);

        self::assertSame(1, $this->shopA->from(Article::class)->withDeleted()->count());
    }

    public function testWithDeletedNeedsASoftDelete(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Shop::class.' has no #[SoftDelete]');
        $this->database->from(Shop::class)->withDeleted();
    }
}
