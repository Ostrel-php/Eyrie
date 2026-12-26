<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests;

use Eyrie\Database;
use Eyrie\Exception\EyrieException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Tests\Fixtures\AccountsPartial\Voucher;
use Eyrie\Tests\Fixtures\Filters\Only;
use Eyrie\Tests\Fixtures\Native\Article;
use Eyrie\Tests\Fixtures\Native\Comment;
use Eyrie\Tests\Fixtures\Native\Label;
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
            $db->insert(new Label('hot'));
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

    public function testJoinsInsideASubqueryHaveTheConditionOfTheTenant(): void
    {
        $query = $this->shopA->from(Shop::class)->where(fn (Shop $s) => $this->shopA->from(Comment::class)->any(static fn (Comment $c) => 'news' === $c->article->slug && $c->shopId === $s->id));
        [$sql] = $query->toSql();

        self::assertStringContainsString('"s1.article"."shop_id" = ?', $sql);
        self::assertSame(['A'], array_column($query->toList(), 'name'));
    }

    public function testTheJoinsOfAFilterHaveTheConditionOfTheTenant(): void
    {
        $news = $this->shopA->filtered(new Only(Comment::class, static fn (Comment $c) => 'news' === $c->article->slug));
        $articles = $news->from(Article::class)->where(static fn (Article $a) => 2 === \count($a->comments));

        self::assertMatchesRegularExpression('/LEFT JOIN "native_articles" ("f\w+\.article") ON \1\."id" = "f\w+"\."article_id" AND \1\."shop_id" = \?/', $articles->toSql()[0]);
        self::assertSame(1, $articles->count());
    }

    public function testAJoinInsideASubqueryNeedsTheTenant(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Comment::class.' has a #[Tenant]: choose it with forTenant()');
        $this->database->from(Shop::class)->where(fn (Shop $s) => $this->database->from(Comment::class)->any(static fn (Comment $c) => 'news' === $c->article->slug))->count();
    }

    public function testTheForeignKeyToAnotherTenantIsNotErased(): void
    {
        $other = $this->database->forTenant($this->b)->from(Article::class)->first() ?? self::fail();
        $this->database->execute('UPDATE "native_comments" SET "about_id" = ? WHERE "body" = ? AND "shop_id" = ?', [$other->id, 'First', $this->a->id]);
        $comment = $this->shopA->from(Comment::class)->where(static fn (Comment $c) => 'First' === $c->body)->include(static fn (Comment $c) => $c->about)->first() ?? self::fail();
        self::assertNull($comment->about);

        $comment->body = 'Edited';
        $this->shopA->update($comment);
        self::assertSame([[$other->id]], $this->database->fetchAll('SELECT "about_id" FROM "native_comments" WHERE "body" = ?', ['Edited']));
    }

    public function testAnIncludedEntityOfAnotherTenantThrows(): void
    {
        $other = $this->database->forTenant($this->b)->from(Article::class)->first() ?? self::fail();
        $this->database->execute('UPDATE "native_comments" SET "article_id" = ? WHERE "body" = ? AND "shop_id" = ?', [$other->id, 'First', $this->a->id]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Comment::class.'::$article cannot be null, and its '.Article::class.' is missing: its row belongs to another tenant');
        $this->shopA->from(Comment::class)->include(static fn (Comment $c) => $c->article)->toList();
    }

    public function testAnInnerQueryOfAnotherTenantIsRefused(): void
    {
        $shopB = $this->database->forTenant($this->b);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('which has not the tenant of the inner one for '.Comment::class);
        $this->shopA->from(Article::class)->where(static fn (Article $a) => $shopB->from(Comment::class)->any(static fn (Comment $c) => $c->body === $a->title))->count();
    }

    public function testAReferenceCanBeStoredInASession(): void
    {
        $label = new Label('stored');
        $this->database->forTenant($this->a->id)->insert($label); // its shop is a reference
        $stored = unserialize(serialize($label));

        self::assertInstanceOf(Label::class, $stored);
        self::assertSame($this->a->id, $stored->shop->id);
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

        try {
            $this->shopA->update($theirs);
            self::fail('the row belongs to shop B');
        } catch (EyrieException $e) {
            self::assertInstanceOf(StaleEntityException::class, $e);
        }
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
        $this->shopA->upsert(static fn (Label $l) => [$l->shop, $l->name], $hot = new Label('hot', 'red'));
        self::assertSame('red', $this->shopA->from(Label::class)->where(static fn (Label $l) => $l->id === $hot->id)->first()?->color);
        self::assertSame([''], array_column($this->database->forTenant($this->b)->from(Label::class)->toList(), 'color'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must contain its #[Tenant]');
        $this->shopA->upsert(static fn (Label $l) => $l->id, $hot);
    }

    public function testAFailedSoftDeleteOfSeveralEntitiesPutsBackTheirDate(): void
    {
        $news = $this->shopA->from(Article::class)->where(static fn (Article $a) => 'news' === $a->slug)->first() ?? self::fail();
        try {
            $this->shopA->softDelete($news, $this->a);
            self::fail('a shop has no #[SoftDelete]');
        } catch (\LogicException) {
        }
        self::assertNull($news->deletedAt);
        self::assertSame(2, $this->shopA->from(Article::class)->count());
    }

    public function testAnUpsertRestoresTheDeletedRowOfItsKey(): void
    {
        $old = $this->shopA->from(Article::class)->where(static fn (Article $a) => 'old' === $a->slug)->first() ?? self::fail();
        $this->shopA->softDelete($old);

        $again = new Article('old', 'Restored');
        $this->shopA->upsert(static fn (Article $a) => [$a->shop, $a->slug], $again, new Article('new'));

        self::assertSame($old->id, $again->id);
        self::assertNull($again->deletedAt);
        self::assertSame(['Restored'], $this->shopA->from(Article::class)->where(static fn (Article $a) => 'old' === $a->slug)->select(static fn (Article $a) => $a->title)->toList());
        self::assertSame(3, $this->shopA->from(Article::class)->withDeleted()->count());

        $deleted = new Article('old');
        $deleted->deletedAt = new \DateTimeImmutable('2026-01-01');
        $this->shopA->upsert(static fn (Article $a) => [$a->shop, $a->slug], $deleted);
        self::assertSame(1, $this->shopA->from(Article::class)->onlyDeleted()->count(), 'the state of the entity is written');
    }

    public function testAKeyThatLeavesTheDeletedRowsOut(): void
    {
        if (self::isMysql()) {
            self::markTestSkipped('MySQL and MariaDB have no partial index');
        }
        self::tables($this->database, __DIR__.'/Fixtures/AccountsPartial');
        $this->database->insert($deleted = new Voucher('v'));
        $this->database->softDelete($deleted);

        $this->database->insertMissing(static fn (Voucher $v) => $v->code, $first = new Voucher('v'));
        $this->database->insertMissing(static fn (Voucher $v) => $v->code, $same = new Voucher('v'));
        $this->database->upsert(static fn (Voucher $v) => $v->code, $updated = new Voucher('v'));

        self::assertNotSame($deleted->id, $first->id);
        self::assertSame([$first->id, $first->id], [$same->id, $updated->id]);
        self::assertSame(1, $this->database->from(Voucher::class)->onlyDeleted()->count());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A deleted '.Voucher::class.' is given to an upsert whose key leaves the deleted rows out');
        $this->database->upsert(static fn (Voucher $v) => $v->code, $deleted);
    }

    public function testRawSqlHasTheConditionsOfTheTenantAndOfTheSoftDelete(): void
    {
        $sql = 'SELECT * FROM native_articles WHERE slug <> ?';
        self::assertSame(2, $this->shopA->fromSql(Article::class, $sql, ['x'])->count());
        self::assertSame(4, $this->database->allTenants()->fromSql(Article::class, $sql, ['x'])->count());
        $this->shopA->softDelete($this->shopA->fromSql(Article::class, $sql, ['news'])->first() ?? self::fail());
        self::assertSame(['news'], $this->shopA->fromSql(Article::class, $sql, ['x'])->select(static fn (Article $a) => $a->slug)->toList());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Article::class.' has a #[Tenant]: choose it with forTenant()');
        $this->database->fromSql(Article::class, $sql, ['x'])->count();
    }

    public function testInsertMissingRefusesASoftDeletedEntity(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(Article::class.' has a #[SoftDelete]: insertMissing() would leave a deleted row');
        $this->shopA->insertMissing(static fn (Article $a) => [$a->shop, $a->slug], new Article('old'));
    }

    public function testPathsHaveTheConditionOfTheTenant(): void
    {
        [$sql, $params] = $this->shopA->from(Comment::class)->orderByPath('article.title')->toSql();
        self::assertStringContainsString('"t0.article"."shop_id" = ?', $sql);
        self::assertContains($this->a->id, $params);
        self::assertSame(2, $this->shopA->from(Comment::class)->wherePath('article.slug', '=', 'news')->count());
    }

    public function testLinksStayInTheTenant(): void
    {
        $news = $this->shopA->from(Article::class)->where(static fn (Article $a) => 'news' === $a->slug)->first() ?? self::fail();
        $ours = $this->shopA->from(Label::class)->first() ?? self::fail();
        $theirs = $this->database->forTenant($this->b)->from(Label::class)->first() ?? self::fail();
        self::assertSame(1, $this->shopA->link($news, static fn (Article $a) => $a->labels, $ours));

        foreach ([$theirs, $this->database->reference(Label::class, $theirs->id)] as $target) {
            try {
                $this->shopA->link($news, static fn (Article $a) => $a->labels, $target);
                self::fail('the label belongs to shop B');
            } catch (\LogicException $e) {
                self::assertStringContainsString('belongs to another tenant', $e->getMessage());
            }
        }
        $this->expectException(\LogicException::class);
        $this->shopA->unlink($this->database->reference(Article::class, $news->id + 2), static fn (Article $a) => $a->labels, $ours);
    }

    public function testAnUnchangedRowIsNotStaleOnMysql(): void
    {
        self::isMysql() || self::markTestSkipped('MySQL and MariaDB count the changed rows only, without ATTR_FOUND_ROWS');
        $raw = new Database(\PDO::connect((string) getenv('DB_DSN'), getenv('DB_USER') ?: null, getenv('DB_PASSWORD') ?: null), static::cacheDir());
        $raw->pdo->beginTransaction();
        try {
            $raw->allTenants()->insert($shop = new Shop('C'));
            $db = $raw->forTenant($shop);
            $db->insert($label = new Label('cold'));
            $db->update($label);
            self::assertSame('cold', $db->from(Label::class)->first()?->name);
        } finally {
            $raw->pdo->rollBack();
        }
    }

    public function testATenantCanBeAValue(): void
    {
        [, $params] = $this->database->forTenant(\App\UserStatus::Active)->from(Comment::class)->toSql();
        self::assertContains('active', $params);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A tenant is an entity, or a value stored as an integer or a text: stdClass given');
        $this->database->forTenant(new \stdClass());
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
