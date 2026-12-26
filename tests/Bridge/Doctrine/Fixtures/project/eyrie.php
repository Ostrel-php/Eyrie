<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// An application that uses Doctrine: eyrie.php is what the port makes of it

namespace Eyrie\Tests\Bridge\Doctrine\Fixtures\Eyrie;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Eyrie\Database;
use Eyrie\FindsEntities;
use Eyrie\Results;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Line;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use Twig\Environment;

/**
 * The articles.
 */
class ArticleRepository
{
    /** @use FindsEntities<Article> */
    use FindsEntities;

    private const string ENTITY = Article::class;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<Article> */
    public function published(): array
    {
        /* @doctrine
        return $this->createQueryBuilder('a')
            ->where('a.status = :status')
            ->setParameter('status', Status::Published)
            ->orderBy('a.id')
            ->getQuery()
            ->getResult();
        */
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->status === Status::Published)
            ->orderBy(fn(Article $a) => $a->id)
            ->toList();
    }

    /**
     * @param list<string> $tags
     *
     * @return list<Article>
     */
    public function search(?string $title, ?Writer $author, array $tags, string $sort, string $direction): array
    {
        /* @doctrine
        $qb = $this->createQueryBuilder('a')
            ->addSelect('w')
            ->join('a.author', 'w');

        // the filters of the form
        if (null !== $title) {
            $qb->andWhere('a.title LIKE :title')->setParameter('title', '%'.addcslashes($title, '%_').'%');
        }
        if ($author) {
            $qb->andWhere('a.author = :author');
            $qb->setParameter('author', $author);
        }
        if ([] !== $tags) {
            $qb->join('a.tags', 't')
                ->andWhere('t.name IN (:tags)')
                ->setParameter('tags', $tags);
        }
        $qb->orderBy('a.'.$sort, $direction)->addOrderBy('a.id');
        $query = $qb->getQuery();

        return $query->getResult();
        */
        $qb = $this->db->from(Article::class);

        // the filters of the form
        if (null !== $title) {
            $qb = $qb->where(fn(Article $a) => str_contains($a->title, $title));
        }
        if ($author) {
            $qb = $qb->where(fn(Article $a) => $a->author === $author);
        }
        if ([] !== $tags) {
            $qb = $qb->where(fn(Article $a) => array_any($a->tags, fn(Tag $t) => in_array($t->name, $tags, true)));
        }
        $qb = $qb->orderByPath($sort, 'DESC' === strtoupper($direction) ? \SortDirection::Descending : \SortDirection::Ascending)->orderBy(fn(Article $a) => $a->id);

        return $qb->include(fn(Article $a) => $a->author)->toList();
    }

    /** @return \Eyrie\Query<Article> */
    public function visible(): \Eyrie\Query
    {
        /* @doctrine
        return $this->createQueryBuilder('a')->andWhere('a.status = :visible')->setParameter('visible', Status::Published);
        */
        return $this->db->from(Article::class)->where(fn(Article $a) => $a->status === Status::Published);
    }

    public function countVisible(int $views): int
    {
        /* @doctrine
        return (int) $this->visible()
            ->select('COUNT(a.id)')
            ->andWhere('a.views >= :views')
            ->setParameter('views', $views)
            ->getQuery()
            ->getSingleScalarResult();
        */
        return (int) $this->visible()
            ->where(fn(Article $a) => $a->views >= $views)
            ->count();
    }

    /** @return list<Line> */
    public function lines(): array
    {
        /* @doctrine
        return $this->visible()->select('NEW '.Line::class.'(a.title, w.name)')->join('a.author', 'w')->orderBy('a.id')->getQuery()->getResult();
        */
        return $this->visible()
            ->orderBy(fn(Article $a) => $a->id)
            ->select(fn(Article $a) => new Line($a->title, $a->author->name))
            ->toList();
    }

    /** @param list<string> $words */
    public function withWords(array $words): array
    {
        /* @doctrine
        $qb = $this->createQueryBuilder('a');
        foreach ($words as $i => $word) {
            $qb->orWhere("a.title LIKE :word$i")->setParameter("word$i", '%'.$word.'%');
        }

        return $qb->orderBy('a.id')->getQuery()->getResult();
        */
        $query = $this->db->from(Article::class);
        // TODO eyrie: "%" and "_" in the value of a LIKE are now plain characters
        if ([] !== $words) {
            $query = $query->where(fn(Article $a) => array_any($words, fn($word) => str_contains($a->title, $word)));
        }

        return $query->orderBy(fn(Article $a) => $a->id)->toList();
    }

    public function page(int $page, int $size): Results
    {
        /* @doctrine
        $query = $this->createQueryBuilder('a')
            ->leftJoin('a.comments', 'c')->addSelect('c')
            ->orderBy('a.id', 'DESC')
            ->setFirstResult(($page - 1) * $size)
            ->setMaxResults($size)
            ->getQuery();

        return new Paginator($query);
        */
        // TODO eyrie: the number of results is now read by count() on this object, and the results by foreach: see Eyrie\Results
        return new Results($this->db->from(Article::class)
            ->include(fn(Article $a) => $a->comments)
            ->orderByDescending(fn(Article $a) => $a->id), ($page - 1) * $size, $size);
    }

    /** @return array{int, list<Article>} */
    public function counted(bool $featured): array
    {
        /* @doctrine
        $qb = $this->createQueryBuilder('a')->where('a.views > 0');
        if ($featured) {
            $qb->andWhere('a.featured = true');
        }
        $count = (clone $qb)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();

        return [(int) $count, $qb->orderBy('a.views', 'DESC')->addOrderBy('a.id')->setMaxResults(2)->getQuery()->getResult()];
        */
        $query = $this->db->from(Article::class)->where(fn(Article $a) => $a->views > 0);
        if ($featured) {
            $query = $query->where(fn(Article $a) => $a->featured === true);
        }
        $count = $query->count();

        return [(int) $count, $query->orderByDescending(fn(Article $a) => $a->views)
            ->orderBy(fn(Article $a) => $a->id)
            ->take(2)
            ->toList()];
    }

    /** The value of the parameter changes after setParameter(). */
    public function changed(int $views): array
    {
        /* @doctrine
        $qb = $this->createQueryBuilder('a')->where('a.views >= :views')->setParameter('views', $views)->orderBy('a.id');
        $views = 1000;

        return [$views, $qb->getQuery()->getResult()];
        */
        $query = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->views >= $views)
            ->orderBy(fn(Article $a) => $a->id);
        $views = 1000;

        return [$views, $query->toList()];
    }

    /** @return list<Article> */
    public function byStatus(Status ...$status): array
    {
        return $this->findBy(['status' => $status], ['id' => 'DESC'], 2);
    }

    /** @return \Eyrie\Query<Article> */
    private function discussed(): \Eyrie\Query
    {
        /* @doctrine
        return $this->createQueryBuilder('a')->addSelect('c')->join('a.comments', 'c');
        */
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => count($a->comments) > 0)
            ->include(fn(Article $a) => $a->comments);
    }

    /** The comments are sorted, and not the articles. */
    public function discussion(int $id): ?Article
    {
        /* @doctrine
        return $this->discussed()->andWhere('a.id = :id')->setParameter('id', $id)->orderBy('c.id')->getQuery()->getOneOrNullResult();
        */
        return $this->discussed()
            ->where(fn(Article $a) => $a->id === $id)
            ->first();
    }

    public function save(Article $article, bool $flush = false): void
    {
        /* @doctrine
        $this->getEntityManager()->persist($article);
        */
        // TODO eyrie: written here, whatever the parameter that asked for a flush()
        $this->db->insert($article);

        /* @doctrine
        if ($flush) {
            $this->getEntityManager()->flush();
        }
        */
    }
}

class WriterRepository extends EntityRepository
{
    public function __construct(EntityManagerInterface $em, private readonly Database $db)
    {
        parent::__construct($em, $em->getClassMetadata(Writer::class));
    }

    public function adults(): array
    {
        /* @doctrine
        return $this->getEntityManager()
            ->createQuery('SELECT w FROM '.Writer::class.' w WHERE w.age >= :age ORDER BY w.name')
            ->setParameter('age', 18)
            ->getResult();
        */
        return $this->db->from(Writer::class)
            ->where(fn(Writer $w) => $w->age >= 18)
            ->orderBy(fn(Writer $w) => $w->name)
            ->toList();
    }

    private function aged(): QueryBuilder
    {
        // TODO eyrie: the code that calls this method still needs its query builder: Doctrine refuses the query: [Syntax Error] line 0, col 7: Error: Expected known function, got 'DECADE_OF'
        return $this->createQueryBuilder('w')->andWhere('w.age IS NOT NULL');
    }

    /** A function of the application: the query is left, with the one that it starts from. */
    public function decades(): array
    {
        // TODO eyrie: Doctrine refuses the query: [Syntax Error] line 0, col 7: Error: Expected known function, got 'DECADE_OF'
        return $this->aged()->select('DECADE_OF(w.age)')->getQuery()->getSingleColumnResult();
    }

    /** Uses what only Doctrine has. */
    public function table(): string
    {
        return $this->getClassMetadata()->getTableName();
    }
}

final class Blog
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly ArticleRepository $articles, private readonly Database $db)
    {
    }

    public function article(int $id): ?Article
    {
        /* @doctrine
        return $this->em->find(Article::class, $id);
        */
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->first();
    }

    public function locked(int $id): ?Article
    {
        /* @doctrine
        return $this->em->find(Article::class, $id, LockMode::PESSIMISTIC_WRITE);
        */
        return $this->db->from(Article::class)
            ->forUpdate()
            ->where(fn(Article $a) => $a->id === $id)
            ->first();
    }

    public function titled(string $title): ?Article
    {
        /* @doctrine
        return $this->articles->findOneByTitle($title);
        */
        return $this->articles->findOneBy(['title' => $title]);
    }

    /** @return list<Tag> */
    public function tags(): array
    {
        /* @doctrine
        return $this->tags->findBy([], ['name' => 'DESC']);
        */
        return $this->db->from(Tag::class)
            ->orderByDescending(fn(Tag $t) => $t->name)
            ->toList();
    }

    public function tag(string $name): ?Tag
    {
        /* @doctrine
        $tags = $this->em->getRepository(Tag::class);

        return $tags->findOneBy(['name' => $name]);
        */
        return $this->db->from(Tag::class)
            ->where(fn(Tag $t) => $t->name === $name)
            ->first();
    }

    /** @return list<Article> */
    public function reviewedBy(?Writer $reviewer): array
    {
        /* @doctrine
        return $this->em->getRepository(Article::class)->findBy(['reviewer' => $reviewer], ['id' => 'ASC']);
        */
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->reviewer === $reviewer)
            ->orderBy(fn(Article $a) => $a->id)
            ->toList();
    }

    public function numberOf(Writer $author): int
    {
        /* @doctrine
        return $this->em->getRepository(Article::class)->count(['author' => $author, 'status' => [Status::Published, Status::Draft]]);
        */
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->author === $author && in_array($a->status, [Status::Published, Status::Draft], true))
            ->count();
    }

    /** @return list<Article> */
    public function popular(int $views): array
    {
        /* @doctrine
        return $this->articles->visible()->andWhere('a.views > :views')->setParameter('views', $views)->orderBy('a.id')->getQuery()->getResult();
        */
        return $this->articles->visible()
            ->where(fn(Article $a) => $a->views > $views)
            ->orderBy(fn(Article $a) => $a->id)
            ->toList();
    }

    /** @return list<array{name: string, articles: int}> */
    public function authors(): array
    {
        /* @doctrine
        return $this->em->createQueryBuilder()
            ->select('w.name', 'COUNT(a.id) AS articles')
            ->from(Article::class, 'a')
            ->join('a.author', 'w')
            ->groupBy('w.name')
            ->orderBy('w.name')
            ->getQuery()
            ->getArrayResult();
        */
        return $this->db->from(Article::class)
            ->groupBy(
                fn(Article $a) => $a->author->name,
                fn(string $name, array $rows) => ['name' => $name, 'articles' => count($rows)],
            )
            ->orderBy(fn(array $row) => $row['name'])
            ->toList();
    }

    /** @return list<string> */
    public function titles(): array
    {
        $titles = [];
        /* @doctrine
        foreach ($this->em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.title')->toIterable() as $article) {
            $titles[] = $article->title;
        }
        */
        foreach ($this->db->from(Article::class)->orderBy(fn(Article $a) => $a->title) as $article) {
            $titles[] = $article->title;
        }

        return $titles;
    }

    public function archive(int $views): int
    {
        /* @doctrine
        return $this->em->createQueryBuilder()
            ->update(Article::class, 'a')
            ->set('a.status', ':status')
            ->where('a.views < :views')
            ->setParameters(new \Doctrine\Common\Collections\ArrayCollection([new Query\Parameter('status', Status::Archived), new Query\Parameter('views', $views)]))
            ->getQuery()
            ->execute();
        */
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->views < $views)
            ->update(fn(Article $a) => ['status' => Status::Archived]);
    }

    /** @return list<Article> */
    public function native(): array
    {
        // TODO eyrie: native SQL: see fromSql(), fetchAll() and execute() of Eyrie\Database
        return $this->em->createNativeQuery('SELECT 1', new Query\ResultSetMapping())->getResult();
    }
}

/** Writes the articles. */
final class Editor
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly ArticleRepository $articles, private readonly Database $db)
    {
    }

    public function create(Writer $author, string $title): Article
    {
        $article = $this->article($author, $title);
        /* @doctrine
        $this->em->persist($article);
        $this->em->flush();
        */
        $this->db->insert($article);

        return $article;
    }

    private function article(Writer $author, string $title): Article
    {
        $article = new Article();
        $article->author = $author;
        $article->title = $title;
        $article->status = Status::Draft;
        $article->views = 0;

        return $article;
    }

    public function rename(int $id, string $title): bool
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->first();
        if (null === $article) {
            return false;
        }
        $changes = $this->db->track($article);
        $article->title = $title;
        $article->views += 1;
        /* @doctrine
        $this->em->flush();
        */
        $changes->save();

        return true;
    }

    public function publish(int $id): void
    {
        $article = $this->articles->find($id) ?? throw new \InvalidArgumentException('No article');
        $changes = $this->db->track($article);
        $article->publish();
        /* @doctrine
        $this->em->flush();
        */
        $changes->save();
    }

    /** The article comes from the caller, such as a controller. */
    public function read(Article $article): void
    {
        $changes = $this->db->track($article);
        ++$article->views;
        /* @doctrine
        $this->em->flush();
        */
        $changes->save();
    }

    public function publishAll(Writer $author): int
    {
        $articles = $this->articles->findBy(['author' => $author]);
        $changes = $this->db->track(...$articles);
        foreach ($articles as $article) {
            $article->publish();
        }
        /* @doctrine
        $this->em->flush();
        */
        $changes->save();

        return \count($articles);
    }

    public function archiveOne(Writer $author): void
    {
        foreach ($this->articles->findBy(['author' => $author]) as $article) {
            if (0 === $article->views) {
                $changes = $this->db->track($article);
                $article->status = Status::Archived;
                /* @doctrine
                $this->em->flush();
                */
                $changes->save();
            }
        }
    }

    /** The comments are written with the article. */
    public function createWithComments(Writer $author, string $title, string ...$comments): void
    {
        $article = $this->article($author, $title);
        foreach ($comments as $body) {
            $comment = new Comment();
            $comment->article = $article;
            $comment->body = $body;
            /* @doctrine
            $article->comments->add($comment);
            */
            $article->comments[] = $comment;
        }
        /* @doctrine
        foreach ($this->em->getRepository(Tag::class)->findAll() as $tag) {
            $article->tags->add($tag);
        }
        */
        foreach ($this->db->from(Tag::class)->toList() as $tag) {
            $article->tags[] = $tag;
        }
        /* @doctrine
        $this->em->persist($article);
        $this->em->flush();
        */
        $this->db->transaction(function () use ($article): void {
            $this->db->insert($article, ...$article->comments);
            $this->db->link($article, fn(Article $a) => $a->tags, ...$article->tags);
        });
    }

    public function comment(int $id, int $writer, string $body): void
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->first();
        $comment = new Comment();
        $comment->article = $article;
        /* @doctrine
        $comment->writer = $this->em->getReference(Writer::class, $writer);
        */
        $comment->writer = $this->db->reference(Writer::class, $writer);
        $comment->body = $body;
        /* @doctrine
        $article->comments->add($comment);
        */
        $article->comments[] = $comment;
        /* @doctrine
        $this->em->flush();
        */
        $this->db->insert($comment);
    }

    public function moderate(int $id): void
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->first();
        $deleted = [];
        foreach ($article->comments as $comment) {
            if ('Spam' === $comment->body) {
                $deleted[] = $comment;
                /* @doctrine
                $article->comments->removeElement($comment);
                */
                $article->comments = array_values(array_filter($article->comments, static fn(Comment $item) => !($item === $comment || isset($item->id, $comment->id) && $item->id === $comment->id)));
            }
        }
        /* @doctrine
        $this->em->flush();
        */
        $this->db->delete(...$deleted);
    }

    /** @param list<string> $names */
    public function retag(int $id, array $names): void
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->tags)
            ->first();
        $tags = $article->tags;
        /* @doctrine
        $article->tags->clear();
        */
        $article->tags = [];
        /* @doctrine
        foreach ($this->em->getRepository(Tag::class)->findBy(['name' => $names]) as $tag) {
            $article->tags->add($tag);
        }
        */
        foreach ($this->db->from(Tag::class)
            ->where(fn(Tag $t) => in_array($t->name, $names, true))
            ->toList() as $tag) {
            $article->tags[] = $tag;
        }
        /* @doctrine
        $this->em->flush();
        */
        $this->db->transaction(function () use ($article, $tags): void {
            $this->db->unlink($article, fn(Article $a) => $a->tags, ...$tags);
            $this->db->link($article, fn(Article $a) => $a->tags, ...$article->tags);
        });
    }

    public function delete(int $id): void
    {
        /* @doctrine
        $comment = $this->em->find(Comment::class, $id);
        */
        $comment = $this->db->from(Comment::class)
            ->where(fn(Comment $c) => $c->id === $id)
            ->first();
        if (null !== $comment) {
            /* @doctrine
            $this->em->remove($comment);
            $this->em->flush();
            */
            $this->db->delete($comment);
        }
    }

    /** The comments are deleted with the article. */
    public function deleteArticle(int $id): void
    {
        /* @doctrine
        $article = $this->em->getRepository(Article::class)->find($id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->first();
        /* @doctrine
        $this->em->remove($article);
        $this->em->flush();
        */
        $this->db->delete($article, ...$article->comments);
    }

    public function deleteSpam(): void
    {
        $deleted = [];
        /* @doctrine
        foreach ($this->em->getRepository(Comment::class)->findBy(['body' => 'Spam']) as $comment) {
            $this->em->remove($comment);
        }
        */
        foreach ($this->db->from(Comment::class)
            ->where(fn(Comment $c) => $c->body === 'Spam')
            ->toList() as $comment) {
            $deleted[] = $comment;
        }
        /* @doctrine
        $this->em->flush();
        */
        $this->db->delete(...$deleted);
    }

    /** One transaction for everything. */
    public function answer(int $id, string $body): void
    {
        /* @doctrine
        $comment = $this->em->find(Comment::class, $id);
        */
        $comment = $this->db->from(Comment::class)
            ->where(fn(Comment $c) => $c->id === $id)
            ->include(fn(Comment $c) => $c->article)
            ->first();
        $answer = new Comment();
        $answer->article = $comment->article;
        $answer->body = $body;
        /* @doctrine
        $this->em->persist($answer);
        */
        $changes = $this->db->track($comment->article);
        $comment->article->views += 10;
        /* @doctrine
        $this->em->remove($comment);
        $this->em->flush();
        */
        $this->db->transaction(function () use ($answer, $changes, $comment): void {
            $this->db->insert($answer);
            $changes->save();
            $this->db->delete($comment);
        });
    }

    /** @param list<string> $titles */
    public function import(Writer $author, array $titles): void
    {
        $inserted = [];
        foreach ($titles as $i => $title) {
            /* @doctrine
            $this->em->persist($this->article($author, $title));
            */
            $inserted[] = $this->article($author, $title);
            if (1 === $i % 2) {
                /* @doctrine
                $this->em->flush();
                */
                $this->db->insert(...$inserted);
                $inserted = [];
            }
        }
        /* @doctrine
        $this->em->flush();
        */
        $this->db->insert(...$inserted);
    }

    /** The article is new, or it exists. */
    public function write(?int $id, Writer $author, string $title): void
    {
        /* @doctrine
        $article = null === $id ? $this->article($author, $title) : $this->em->find(Article::class, $id);
        */
        $article = null === $id ? $this->article($author, $title) : $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->first();
        $article->title = $title;
        /* @doctrine
        $this->em->persist($article);
        $this->em->flush();
        */
        // TODO eyrie: the entity is new or not: insert() when it has no primary key
        if (isset($article->id)) {
            $this->db->update($article);
        } else {
            $this->db->insert($article);
        }
    }

    public function save(Writer $author, string $title): void
    {
        $this->articles->save($this->article($author, $title), true);
        $first = $this->article($author, $title.' 2');
        $this->articles->save($first);
        /* @doctrine
        $this->em->flush();
        */
    }

    public function move(int $from, int $to): int
    {
        /* @doctrine
        return $this->em->wrapInTransaction(function (EntityManagerInterface $em) use ($from, $to): int {
            $comments = $em->getRepository(Comment::class)->findBy(['article' => $from]);
            foreach ($comments as $comment) {
                $comment->article = $em->getReference(Article::class, $to);
            }

            return \count($comments);
        });
        */
        return $this->db->transaction(function (Database $db) use ($from, $to): int {
            $comments = $db->from(Comment::class)
                ->where(fn(Comment $c) => $c->article->id === $from)
                ->toList();
            $changes = $db->track(...$comments);
            foreach ($comments as $comment) {
                $comment->article = $db->reference(Article::class, $to);
            }
            $changes->save();

            return \count($comments);
        });
    }

    /** The changes come from code that is not followed. */
    public function apply(callable $change): void
    {
        /* @doctrine
        $change($this->em->find(Article::class, 1));
        */
        $change($this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === 1)
            ->first());
        // TODO eyrie: no change was found for this flush()
        $this->em->flush();
    }

    /** @return list<string> */
    public function summary(int $id): array
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->author)
            ->include(fn(Article $a) => $a->comments)
            ->include(fn(Article $a) => $a->tags)
            ->first();
        /* @doctrine
        $names = $article->tags->map(static fn (Tag $tag) => $tag->name)->toArray();
        */
        $names = array_map(static fn (Tag $tag) => $tag->name, $article->tags);
        /* @doctrine
        $rated = $article->comments->filter(static fn (Comment $comment) => null !== $comment->rating);
        */
        $rated = array_filter($article->comments, static fn (Comment $comment) => null !== $comment->rating);
        /* @doctrine
        if ($article->comments->exists(static fn (int $key, Comment $comment) => 'Spam' === $comment->body) && !$article->tags->isEmpty()) {
            $names[] = 'spam';
        }
        */
        if (array_any($article->comments, static fn (Comment $comment) => 'Spam' === $comment->body) && [] !== $article->tags) {
            $names[] = 'spam';
        }
        /* @doctrine
        $first = $rated->first() ?: null;
        */
        $first = array_first($rated);

        /* @doctrine
        return [...$names, (string) $rated->count(), $first?->body ?? '', $article->author->name];
        */
        return [...$names, (string) count($rated), $first?->body ?? '', $article->author->name];
    }
}

/** Shows the articles. */
final class Pages
{
    public function __construct(private readonly Database $db, private readonly Environment $twig)
    {
    }

    public function articles(): string
    {
        /* @doctrine
        $articles = $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a')->orderBy('a.id')->getQuery()->getResult();
        */
        $articles = $this->db->from(Article::class)
            ->orderBy(fn(Article $a) => $a->id)
            ->include(fn(Article $a) => $a->author)
            ->include(
                fn(Article $a) => $a->comments,
                fn(Comment $c) => $c->writer,
            )
            ->include(
                fn(Article $a) => $a->tags,
                fn(Tag $t) => $t->articles,
            )
            ->toList();
        /* @doctrine
        $featured = $this->em->find(Article::class, 1);
        */
        $featured = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === 1)
            ->include(fn(Article $a) => $a->reviewer)
            ->first();

        return $this->twig->render('articles.html.twig', ['articles' => $articles, 'featured' => $featured]);
    }

    /** @return list<string> */
    public function hidden(int $id, string $collection, string $relation): array
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->first();
        $names = [];
        foreach ($article->$collection ?? [] as $item) {
            $names[] = $item->$relation->name ?? 'nobody';
        }

        return $names;
    }

    /** @return list<bool> */
    public function compare(int $id, Writer $writer): array
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->author)
            ->include(fn(Article $a) => $a->reviewer)
            ->first();
        if (null === $article) {
            return [];
        }

        /* @doctrine
        return [$article->author === $writer, $article->reviewer !== $writer, $writer->articles->contains($article)];
        */
        // TODO eyrie: "articles" is read here: include() it in the query that loads the entity
        return [$article->author->id === ($writer->id ?? null), !($article->reviewer === $writer || isset($article->reviewer->id, $writer->id) && $article->reviewer->id === $writer->id), array_any($writer->articles, static fn(Article $item) => $item === $article || isset($item->id, $article->id) && $item->id === $article->id)];
    }
}
