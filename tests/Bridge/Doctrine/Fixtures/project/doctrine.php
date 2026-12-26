<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// An application that uses Doctrine: eyrie.php is what the port makes of it

namespace Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Line;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use Twig\Environment;

/**
 * The articles.
 *
 * @extends EntityRepository<Article>
 *
 * @method Article|null findOneByTitle(string $title)
 */
class ArticleRepository extends EntityRepository
{
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, $em->getClassMetadata(Article::class));
    }

    /** @return list<Article> */
    public function published(): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.status = :status')
            ->setParameter('status', Status::Published)
            ->orderBy('a.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<string> $tags
     *
     * @return list<Article>
     */
    public function search(?string $title, ?Writer $author, array $tags, string $sort, string $direction): array
    {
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
    }

    public function visible(): QueryBuilder
    {
        return $this->createQueryBuilder('a')->andWhere('a.status = :visible')->setParameter('visible', Status::Published);
    }

    public function countVisible(int $views): int
    {
        return (int) $this->visible()
            ->select('COUNT(a.id)')
            ->andWhere('a.views >= :views')
            ->setParameter('views', $views)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<Line> */
    public function lines(): array
    {
        return $this->visible()->select('NEW '.Line::class.'(a.title, w.name)')->join('a.author', 'w')->orderBy('a.id')->getQuery()->getResult();
    }

    /** @param list<string> $words */
    public function withWords(array $words): array
    {
        $qb = $this->createQueryBuilder('a');
        foreach ($words as $i => $word) {
            $qb->orWhere("a.title LIKE :word$i")->setParameter("word$i", '%'.$word.'%');
        }

        return $qb->orderBy('a.id')->getQuery()->getResult();
    }

    public function page(int $page, int $size): Paginator
    {
        $query = $this->createQueryBuilder('a')
            ->leftJoin('a.comments', 'c')->addSelect('c')
            ->orderBy('a.id', 'DESC')
            ->setFirstResult(($page - 1) * $size)
            ->setMaxResults($size)
            ->getQuery();

        return new Paginator($query);
    }

    /** @return array{int, list<Article>} */
    public function counted(bool $featured): array
    {
        $qb = $this->createQueryBuilder('a')->where('a.views > 0');
        if ($featured) {
            $qb->andWhere('a.featured = true');
        }
        $count = (clone $qb)->select('COUNT(a.id)')->getQuery()->getSingleScalarResult();

        return [(int) $count, $qb->orderBy('a.views', 'DESC')->addOrderBy('a.id')->setMaxResults(2)->getQuery()->getResult()];
    }

    /** The value of the parameter changes after setParameter(). */
    public function changed(int $views): array
    {
        $qb = $this->createQueryBuilder('a')->where('a.views >= :views')->setParameter('views', $views)->orderBy('a.id');
        $views = 1000;

        return [$views, $qb->getQuery()->getResult()];
    }

    /** @return list<Article> */
    public function byStatus(Status ...$status): array
    {
        return $this->findBy(['status' => $status], ['id' => 'DESC'], 2);
    }

    private function discussed(): QueryBuilder
    {
        return $this->createQueryBuilder('a')->addSelect('c')->join('a.comments', 'c');
    }

    /** The comments are sorted, and not the articles. */
    public function discussion(int $id): ?Article
    {
        return $this->discussed()->andWhere('a.id = :id')->setParameter('id', $id)->orderBy('c.id')->getQuery()->getOneOrNullResult();
    }

    public function save(Article $article, bool $flush = false): void
    {
        $this->getEntityManager()->persist($article);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}

class WriterRepository extends EntityRepository
{
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, $em->getClassMetadata(Writer::class));
    }

    public function adults(): array
    {
        return $this->getEntityManager()
            ->createQuery('SELECT w FROM '.Writer::class.' w WHERE w.age >= :age ORDER BY w.name')
            ->setParameter('age', 18)
            ->getResult();
    }

    private function aged(): QueryBuilder
    {
        return $this->createQueryBuilder('w')->andWhere('w.age IS NOT NULL');
    }

    /** A function of the application: the query is left, with the one that it starts from. */
    public function decades(): array
    {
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
    /** @var EntityRepository<Tag> */
    private EntityRepository $tags;

    public function __construct(private readonly EntityManagerInterface $em, private readonly ArticleRepository $articles)
    {
        $this->tags = $em->getRepository(Tag::class);
    }

    public function article(int $id): ?Article
    {
        return $this->em->find(Article::class, $id);
    }

    public function locked(int $id): ?Article
    {
        return $this->em->find(Article::class, $id, LockMode::PESSIMISTIC_WRITE);
    }

    public function titled(string $title): ?Article
    {
        return $this->articles->findOneByTitle($title);
    }

    /** @return list<Tag> */
    public function tags(): array
    {
        return $this->tags->findBy([], ['name' => 'DESC']);
    }

    public function tag(string $name): ?Tag
    {
        $tags = $this->em->getRepository(Tag::class);

        return $tags->findOneBy(['name' => $name]);
    }

    /** @return list<Article> */
    public function reviewedBy(?Writer $reviewer): array
    {
        return $this->em->getRepository(Article::class)->findBy(['reviewer' => $reviewer], ['id' => 'ASC']);
    }

    public function numberOf(Writer $author): int
    {
        return $this->em->getRepository(Article::class)->count(['author' => $author, 'status' => [Status::Published, Status::Draft]]);
    }

    /** @return list<Article> */
    public function popular(int $views): array
    {
        return $this->articles->visible()->andWhere('a.views > :views')->setParameter('views', $views)->orderBy('a.id')->getQuery()->getResult();
    }

    /** @return list<array{name: string, articles: int}> */
    public function authors(): array
    {
        return $this->em->createQueryBuilder()
            ->select('w.name', 'COUNT(a.id) AS articles')
            ->from(Article::class, 'a')
            ->join('a.author', 'w')
            ->groupBy('w.name')
            ->orderBy('w.name')
            ->getQuery()
            ->getArrayResult();
    }

    /** @return list<string> */
    public function titles(): array
    {
        $titles = [];
        foreach ($this->em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.title')->toIterable() as $article) {
            $titles[] = $article->title;
        }

        return $titles;
    }

    public function archive(int $views): int
    {
        return $this->em->createQueryBuilder()
            ->update(Article::class, 'a')
            ->set('a.status', ':status')
            ->where('a.views < :views')
            ->setParameters(new \Doctrine\Common\Collections\ArrayCollection([new Query\Parameter('status', Status::Archived), new Query\Parameter('views', $views)]))
            ->getQuery()
            ->execute();
    }

    /** @return list<Article> */
    public function native(): array
    {
        return $this->em->createNativeQuery('SELECT 1', new Query\ResultSetMapping())->getResult();
    }
}

/** Writes the articles. */
final class Editor
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly ArticleRepository $articles)
    {
    }

    public function create(Writer $author, string $title): Article
    {
        $article = $this->article($author, $title);
        $this->em->persist($article);
        $this->em->flush();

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
        $article = $this->em->find(Article::class, $id);
        if (null === $article) {
            return false;
        }
        $article->title = $title;
        $article->views += 1;
        $this->em->flush();

        return true;
    }

    public function publish(int $id): void
    {
        $article = $this->articles->find($id) ?? throw new \InvalidArgumentException('No article');
        $article->publish();
        $this->em->flush();
    }

    /** The article comes from the caller, such as a controller. */
    public function read(Article $article): void
    {
        ++$article->views;
        $this->em->flush();
    }

    public function publishAll(Writer $author): int
    {
        $articles = $this->articles->findBy(['author' => $author]);
        foreach ($articles as $article) {
            $article->publish();
        }
        $this->em->flush();

        return \count($articles);
    }

    public function archiveOne(Writer $author): void
    {
        foreach ($this->articles->findBy(['author' => $author]) as $article) {
            if (0 === $article->views) {
                $article->status = Status::Archived;
                $this->em->flush();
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
            $article->comments->add($comment);
        }
        foreach ($this->em->getRepository(Tag::class)->findAll() as $tag) {
            $article->tags->add($tag);
        }
        $this->em->persist($article);
        $this->em->flush();
    }

    public function comment(int $id, int $writer, string $body): void
    {
        $article = $this->em->find(Article::class, $id);
        $comment = new Comment();
        $comment->article = $article;
        $comment->writer = $this->em->getReference(Writer::class, $writer);
        $comment->body = $body;
        $article->comments->add($comment);
        $this->em->flush();
    }

    public function moderate(int $id): void
    {
        $article = $this->em->find(Article::class, $id);
        foreach ($article->comments as $comment) {
            if ('Spam' === $comment->body) {
                $article->comments->removeElement($comment);
            }
        }
        $this->em->flush();
    }

    /** @param list<string> $names */
    public function retag(int $id, array $names): void
    {
        $article = $this->em->find(Article::class, $id);
        $article->tags->clear();
        foreach ($this->em->getRepository(Tag::class)->findBy(['name' => $names]) as $tag) {
            $article->tags->add($tag);
        }
        $this->em->flush();
    }

    public function delete(int $id): void
    {
        $comment = $this->em->find(Comment::class, $id);
        if (null !== $comment) {
            $this->em->remove($comment);
            $this->em->flush();
        }
    }

    /** The comments are deleted with the article. */
    public function deleteArticle(int $id): void
    {
        $article = $this->em->getRepository(Article::class)->find($id);
        $this->em->remove($article);
        $this->em->flush();
    }

    public function deleteSpam(): void
    {
        foreach ($this->em->getRepository(Comment::class)->findBy(['body' => 'Spam']) as $comment) {
            $this->em->remove($comment);
        }
        $this->em->flush();
    }

    /** One transaction for everything. */
    public function answer(int $id, string $body): void
    {
        $comment = $this->em->find(Comment::class, $id);
        $answer = new Comment();
        $answer->article = $comment->article;
        $answer->body = $body;
        $this->em->persist($answer);
        $comment->article->views += 10;
        $this->em->remove($comment);
        $this->em->flush();
    }

    /** @param list<string> $titles */
    public function import(Writer $author, array $titles): void
    {
        foreach ($titles as $i => $title) {
            $this->em->persist($this->article($author, $title));
            if (1 === $i % 2) {
                $this->em->flush();
            }
        }
        $this->em->flush();
    }

    /** The article is new, or it exists. */
    public function write(?int $id, Writer $author, string $title): void
    {
        $article = null === $id ? $this->article($author, $title) : $this->em->find(Article::class, $id);
        $article->title = $title;
        $this->em->persist($article);
        $this->em->flush();
    }

    public function save(Writer $author, string $title): void
    {
        $this->articles->save($this->article($author, $title), true);
        $first = $this->article($author, $title.' 2');
        $this->articles->save($first);
        $this->em->flush();
    }

    public function move(int $from, int $to): int
    {
        return $this->em->wrapInTransaction(function (EntityManagerInterface $em) use ($from, $to): int {
            $comments = $em->getRepository(Comment::class)->findBy(['article' => $from]);
            foreach ($comments as $comment) {
                $comment->article = $em->getReference(Article::class, $to);
            }

            return \count($comments);
        });
    }

    /** The changes come from code that is not followed. */
    public function apply(callable $change): void
    {
        $change($this->em->find(Article::class, 1));
        $this->em->flush();
    }

    /** @return list<string> */
    public function summary(int $id): array
    {
        $article = $this->em->find(Article::class, $id);
        $names = $article->tags->map(static fn (Tag $tag) => $tag->name)->toArray();
        $rated = $article->comments->filter(static fn (Comment $comment) => null !== $comment->rating);
        if ($article->comments->exists(static fn (int $key, Comment $comment) => 'Spam' === $comment->body) && !$article->tags->isEmpty()) {
            $names[] = 'spam';
        }
        $first = $rated->first() ?: null;

        return [...$names, (string) $rated->count(), $first?->body ?? '', $article->author->name];
    }
}

/** Shows the articles. */
final class Pages
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Environment $twig)
    {
    }

    public function articles(): string
    {
        $articles = $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a')->orderBy('a.id')->getQuery()->getResult();
        $featured = $this->em->find(Article::class, 1);

        return $this->twig->render('articles.html.twig', ['articles' => $articles, 'featured' => $featured]);
    }

    /** @return list<string> */
    public function hidden(int $id, string $collection, string $relation): array
    {
        $article = $this->em->find(Article::class, $id);
        $names = [];
        foreach ($article->$collection ?? [] as $item) {
            $names[] = $item->$relation->name ?? 'nobody';
        }

        return $names;
    }

    /** @return list<bool> */
    public function compare(int $id, Writer $writer): array
    {
        $article = $this->em->find(Article::class, $id);
        if (null === $article) {
            return [];
        }

        return [$article->author === $writer, $article->reviewer !== $writer, $writer->articles->contains($article)];
    }
}
