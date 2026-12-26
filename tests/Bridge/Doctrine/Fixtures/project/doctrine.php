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
