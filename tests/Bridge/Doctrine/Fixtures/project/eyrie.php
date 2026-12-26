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
use Eyrie\Database;
use Eyrie\FindsEntities;
use Eyrie\Results;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Line;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;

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
        if ([] !== $words) {
            // TODO eyrie: "%" and "_" in the value of a LIKE are now plain characters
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
