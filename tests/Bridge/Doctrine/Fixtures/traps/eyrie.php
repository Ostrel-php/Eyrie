<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// Code whose conversion could lose something in silence: eyrie.php is what the port makes of it

namespace Eyrie\Tests\Bridge\Doctrine\Fixtures\Eyrie;

use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Database;
use Eyrie\FindsEntities;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Twig\Environment;

#[ORM\Entity]
#[ORM\Table(name: 'port_tags')]
#[UniqueEntity(['name'], message: 'Already used')]
class Topic
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    public ?int $id = null;

    #[ORM\Column]
    public ?string $name = null;

    /** @var Collection<int, Tag> */
    #[ORM\ManyToMany(targetEntity: Tag::class)]
    #[Groups(['topic'])]
    public Collection $tags;

    /** @var Collection<string, Writer> */
    #[ORM\ManyToMany(targetEntity: Writer::class, indexBy: 'name')]
    public Collection $writers;

    public function __construct()
    {
        $this->tags = [];
        $this->writers = [];
    }

    public function label(): string
    {
        return $this->name ?? null ?: 'draft';
    }

    public function title(): string|null
    {
        return $this->name ?? null;
    }

    public function isNamed(string $name): bool
    {
        if ($this->name ?? null) {
            return ($this->name ?? null) === $name;
        }

        return ($this->name ?? null) && '' !== $name;
    }

    public function heading(): string
    {
        return '# '.($this->name ?? '');
    }

    public function forget(string $prefix): void
    {
        foreach ($this->tags as $i => $tag) {
            if (str_starts_with($tag->name, $prefix)) {
                unset($this->tags[$i]);
            }
        }
    }

    public function removeWriter(Writer $writer): void
    {
        $this->writers = array_filter($this->writers, static fn(Writer $item) => !($item === $writer || isset($item->id, $writer->id) && $item->id === $writer->id));
    }
}

/** @extends EntityRepository<Writer> */
class PeopleRepository extends EntityRepository
{
    // TODO eyrie: Doctrine cannot create this repository any more: declare it as a service, and inject it in place of getRepository()
    public function __construct(EntityManagerInterface $em, private readonly Database $db)
    {
        parent::__construct($em, $em->getClassMetadata(Writer::class));
    }
    /** @return list<Writer> */
    public function active(): array
    {
        /* @doctrine
        return $this->createQueryBuilder('w')->where('w.active = true')->orderBy('w.id')->getQuery()->getResult();
        */
        return $this->db->from(Writer::class)
            ->where(fn(Writer $w) => $w->active)
            ->orderBy(fn(Writer $w) => $w->id)
            ->toList();
    }

    public function table(): string
    {
        return $this->getClassMetadata()->getTableName();
    }
}

/** @extends EntityRepository<Tag> */
class TagRepository extends EntityRepository
{
    public function __construct(EntityManagerInterface $em, private readonly Database $db)
    {
        parent::__construct($em, $em->getClassMetadata(Tag::class));
    }

    /** @return list<Tag> */
    public function sorted(): array
    {
        /* @doctrine
        return $this->createQueryBuilder('t')->orderBy('t.name')->getQuery()->getResult();
        */
        return $this->db->from(Tag::class)
            ->orderBy(fn(Tag $t) => $t->name)
            ->toList();
    }
}

class CommentRepository
{
    /** @use FindsEntities<Comment> */
    use FindsEntities;

    private const string ENTITY = Comment::class;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<Comment> */
    public function rated(): array
    {
        /* @doctrine
        return $this->createQueryBuilder('c')->where('c.rating IS NOT NULL')->orderBy('c.id')->getQuery()->getResult();
        */
        return $this->db->from(Comment::class)
            ->where(fn(Comment $c) => $c->rating !== null)
            ->orderBy(fn(Comment $c) => $c->id)
            ->toList();
    }
}

/** Reads the articles. */
final class Reader
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly TagRepository $tags, private readonly CommentRepository $comments, private readonly Database $db)
    {
    }

    /** @return list<Comment> */
    public function spam(): array
    {
        return $this->comments->findBy(criteria: ['body' => 'Spam'], limit: 5);
    }

    public function lockedComment(int $id): ?Comment
    {
        /* @doctrine
        return $this->comments->find($id, LockMode::PESSIMISTIC_WRITE);
        */
        return $this->db->from(Comment::class)
            ->forUpdate()
            ->where(fn(Comment $c) => $c->id === $id)
            ->first();
    }

    /** @return list<Tag> */
    public function matching(): array
    {
        return $this->tags->matching(Criteria::create()->setMaxResults(1));
    }

    public function subtitle(int $id): ?string
    {
        /* @doctrine
        return $this->em->createQuery('SELECT a.subtitle FROM '.Article::class.' a WHERE a.id = :id')->setParameter('id', $id)->getSingleScalarResult();
        */
        return ($this->db->from(Article::class)->where(fn(Article $a) => $a->id === $id)->select(fn(Article $a) => $a->subtitle)->take(1)->toList() ?: throw new NoResultException())[0];
    }

    /** @return list<int> */
    public function ratings(int $id): array
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->first();
        /* @doctrine
        $rated = $article->comments->filter(static fn (Comment $comment) => null !== $comment->rating && $comment->rating < 5);
        */
        $rated = array_filter($article->comments, static fn (Comment $comment) => null !== $comment->rating && $comment->rating < 5);

        /* @doctrine
        return array_map(static fn (Comment $comment) => (int) $comment->rating, $rated->getValues());
        */
        return array_map(static fn (Comment $comment) => (int) $comment->rating, array_values($rated));
    }

    /**
     * @param list<Status> $all
     *
     * @return list<Article>
     */
    public function byStatus(Status $status, array $all, array &$labels): array
    {
        /* @doctrine
        $qb = $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a')->where('a.status = :status')->orderBy('a.id');
        $qb->setParameter('status', $status);
        foreach ($all as $status) {
            $labels[] = $status->value;
        }

        return $qb->getQuery()->getResult();
        */
        $query = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->status === $status)
            ->orderBy(fn(Article $a) => $a->id);
        foreach ($all as $status) {
            $labels[] = $status->value;
        }

        return $query->toList();
    }

    /** @return list<Article> */
    public function of(mixed $author): array
    {
        /* @doctrine
        return $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a')->where('a.author = :author')->setParameter('author', $author)->getQuery()->getResult();
        */
        // TODO eyrie: the parameter compared with "author" is read as an entity: compare the identifier of the relation if it is one
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->author === $author)
            ->toList();
    }

    public function others(int $id): int
    {
        /* @doctrine
        $writer = $this->em->find(Writer::class, $id);
        */
        $writer = $this->db->from(Writer::class)
            ->where(fn(Writer $w) => $w->id === $id)
            ->include(fn(Writer $w) => $w->articles)
            ->first();
        $new = new Article();
        $others = 0;
        foreach ($writer->articles as $article) {
            /* @doctrine
            if ($article !== $new) {
                ++$others;
            }
            */
            if ($article->id !== ($new->id ?? null)) {
                ++$others;
            }
        }

        return $others;
    }
}

final class Replica
{
    private EntityManagerInterface $archive;

    public function __construct(private readonly ManagerRegistry $doctrine)
    {
        $this->archive = $doctrine->getManager('archive');
    }

    /** @return list<Article> */
    public function all(): array
    {
        // TODO eyrie: another entity manager than the default one: give its own Eyrie\Database to the class
        return $this->doctrine->getManager('replica')->getRepository(Article::class)->findAll();
    }

    public function archive(Article $article): void
    {
        $this->archive->persist($article);
        // TODO eyrie: another entity manager than the default one: give its own Eyrie\Database to the class
        $this->archive->flush();
    }
}

/** Writes the articles in several steps. */
final class Steps
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Database $db)
    {
    }

    /** @param list<int> $ids */
    public function batch(array $ids): void
    {
        foreach ($ids as $id) {
            /* @doctrine
            $article = $this->em->find(Article::class, $id);
            */
            $article = $this->db->from(Article::class)
                ->where(fn(Article $a) => $a->id === $id)
                ->first();
            $changes = $this->db->track($article);
            $article->views = 1;
            /* @doctrine
            $this->em->flush();
            */
            $changes->save();
        }
        // TODO eyrie: Eyrie keeps no entity: there is nothing to clear
        $this->done(fn () => $this->em->clear());
    }

    private function done(callable $then): void
    {
        $then();
    }

    public function vendor(Writer $author, callable $change): void
    {
        $article = $this->article($author);
        /* @doctrine
        $this->em->persist($article);
        $this->em->flush();
        */
        $this->db->insert($article);
        $change($article);
        /* @doctrine
        $this->em->flush();
        */
        // TODO eyrie: this flush() is removed, because no change was found for it: check that nothing else changes the entities
    }

    private function article(Writer $author): Article
    {
        $article = new Article();
        $article->author = $author;
        $article->title = 'New';
        $article->status = Status::Draft;
        $article->views = 0;

        return $article;
    }

    /** @param array<int, int> $ratings */
    public function rate(int $id, array $ratings): void
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->first();
        $deleted = [];
        $changes = $this->db->track();
        foreach ($article->comments as $comment) {
            if (0 === $ratings[$comment->id]) {
                /* @doctrine
                $this->em->remove($comment);
                */
                $deleted[] = $comment;
            } else {
                $changes->track($comment);
                $comment->rating = $ratings[$comment->id];
            }
        }
        /* @doctrine
        $this->em->flush();
        */
        $this->db->transaction(function () use ($changes, $deleted): void {
            $changes->save();
            $this->db->delete(...$deleted);
        });
    }

    public function number(Article $article): void
    {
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
        $changes = $this->db->track($article);
        $article->subtitle = 0 < $article->id ? 'numbered' : null;
        /* @doctrine
        $this->em->flush();
        */
        $changes->save();
    }

    public function count(int $id): void
    {
        // TODO eyrie: the transaction returns before the end of its changes: write them before each return
        $this->em->wrapInTransaction(function () use ($id): void {
            /* @doctrine
            $article = $this->em->find(Article::class, $id);
            */
            $article = $this->db->from(Article::class)
                ->where(fn(Article $a) => $a->id === $id)
                ->first();
            ++$article->views;
            if ($article->views < 100) {
                return;
            }
            $article->featured = true;
        });
    }

    public function check(int $id): void
    {
        /* @doctrine
        $this->em->wrapInTransaction(function () use ($id): void {
            $article = $this->em->find(Article::class, $id);
            if ($article->views < 10) {
                return;
            }
            ++$article->views;
        });
        */
        $this->db->transaction(function () use ($id): void {
            $article = $this->db->from(Article::class)
                ->where(fn(Article $a) => $a->id === $id)
                ->first();
            if ($article->views < 10) {
                return;
            }
            $changes = $this->db->track($article);
            ++$article->views;
            $changes->save();
        });
    }

    public function commented(Article $article, string $body): void
    {
        $comment = new Comment();
        $comment->article = $article;
        $comment->body = $body;
        /* @doctrine
        $article->comments->add($comment);
        */
        // TODO eyrie: "comments" is read here: include() it in the query that loads the entity
        $article->comments[] = $comment;
        /* @doctrine
        $this->em->persist($article);
        $this->em->flush();
        */
        // TODO eyrie: the entity is new or not: insert() when it has no primary key
        $this->db->transaction(function () use ($article, $comment): void {
            if (isset($article->id)) {
                $this->db->update($article);
                $this->db->insert($comment);
            } else {
                $this->db->insert($article, ...$article->comments);
            }
        });
    }
}

final class Controller extends AbstractController
{
    public function __construct(private readonly Database $db, private readonly Environment $twig)
    {
    }

    // TODO eyrie: the relations of the entity are read, and #[MapEntity] of Eyrie loads them with include: author, comments, tags
    // TODO eyrie: #[MapEntity] of Eyrie has no argument expr
    #[Route('/{slug}')]
    public function show(#[MapEntity(expr: 'repository.findOneBySlug(slug)')] Article $article): string
    {
        return $this->twig->render('show.html.twig', ['article' => $article]);
    }

    #[Route('/{id}/edit')]
    public function edit(#[\Eyrie\Bridge\Symfony\Attribute\MapEntity(include: ['comments'])] Article $article, object $request, bool $isDraft): string
    {
        $form = $this->createForm(ArticleType::class, $article);
        $changes = $this->db->track($article);
        $form->handleRequest($request);
        if ($isDraft) {
            /* @doctrine
            $this->em->flush();
            */
            // TODO eyrie: the entities that the form removes from "comments" are not deleted: delete() them
            $this->db->transaction(function () use ($article, $changes): void {
                $this->db->insert(...array_filter($article->comments, static fn(Comment $comment) => !isset($comment->id)));
                $changes->save();
            });

            return 'draft';
        }
        /* @doctrine
        $this->em->flush();
        */
        // TODO eyrie: the entities that the form removes from "comments" are not deleted: delete() them
        $this->db->transaction(function () use ($article, $changes): void {
            $this->db->insert(...array_filter($article->comments, static fn(Comment $comment) => !isset($comment->id)));
            $changes->save();
        });

        return 'published';
    }
}

final class ArticleType
{
    public function buildForm(object $builder): void
    {
        $builder->add('title')->add('comments');
    }
}

/** The queries of a list, built in many ways. */
final class Listing
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return \Eyrie\Query<Article> */
    private function articles(): \Eyrie\Query
    {
        /* @doctrine
        return $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a');
        */
        return $this->db->from(Article::class);
    }

    /** @return list<Writer> */
    public function writers(int ...$ids): array
    {
        /* @doctrine
        return $this->em->getRepository(Writer::class)->findBy(['id' => $ids], ['id' => 'ASC']);
        */
        return $this->db->from(Writer::class)
            ->where(fn(Writer $w) => in_array($w->id, $ids, true))
            ->orderBy(fn(Writer $w) => $w->id)
            ->toList();
    }

    /** @return list<Article> */
    public function sorted(string $sort): array
    {
        /* @doctrine
        $qb = $this->articles();
        switch ($sort) {
            case 'title':
                $qb->orderBy('a.title', 'DESC');
                break;
            case 'views':
                $qb->orderBy('a.views');
                break;
            default:
                $qb->where('a.id < 3');
        }

        return $qb->addOrderBy('a.id')->getQuery()->getResult();
        */
        $query = $this->articles();
        switch ($sort) {
            case 'title':
                $query = $query->orderByDescending(fn(Article $a) => $a->title);
                break;
            case 'views':
                $query = $query->orderBy(fn(Article $a) => $a->views);
                break;
            default:
                $query = $query->where(fn(Article $a) => $a->id < 3);
        }

        return $query->orderBy(fn(Article $a) => $a->id)->toList();
    }

    /** @return list<Article> */
    public function filtered(?string $title, ?int $views): array
    {
        /* @doctrine
        $qb = $this->articles()->orderBy('a.id');
        if (null !== $title) {
            $qb->andWhere($qb->expr()->orX($qb->expr()->like('a.title', ':title'), $qb->expr()->isNull('a.subtitle')))->setParameter('title', "%$title%");
        } elseif (null !== $views) {
            $qb->andWhere($qb->expr()->gte('a.views', $qb->createNamedParameter($views)));
        } else {
            $qb->setMaxResults(2);
        }

        return $qb->getQuery()->getResult();
        */
        $query = $this->articles()->orderBy(fn(Article $a) => $a->id);
        if (null !== $title) {
            // TODO eyrie: "%" and "_" in the value of a LIKE are now plain characters
            $query = $query->where(fn(Article $a) => str_contains($a->title, $title) || $a->subtitle === null);
        } elseif (null !== $views) {
            $query = $query->where(fn(Article $a) => $a->views >= $views);
        } else {
            $query = $query->take(2);
        }

        return $query->toList();
    }

    /** @return list<mixed> */
    public function hydrated(int $id): array
    {
        /* @doctrine
        $titles = $this->em->createQuery('SELECT a.title FROM '.Article::class.' a ORDER BY a.id')->getResult(Query::HYDRATE_SCALAR_COLUMN);
        */
        $titles = $this->db->from(Article::class)
            ->orderBy(fn(Article $a) => $a->id)
            ->select(fn(Article $a) => $a->title)
            ->toList();
        /* @doctrine
        $rows = $this->em->createQuery('SELECT a.title, a.views FROM '.Article::class.' a ORDER BY a.id')->getResult(Query::HYDRATE_ARRAY);
        */
        $rows = $this->db->from(Article::class)
            ->orderBy(fn(Article $a) => $a->id)
            ->select(fn(Article $a) => ['title' => $a->title, 'views' => $a->views])
            ->toList();
        /* @doctrine
        $count = $this->em->createQuery('SELECT COUNT(a.id) FROM '.Article::class.' a')->getResult(Query::HYDRATE_SINGLE_SCALAR);
        */
        $count = $this->db->from(Article::class)->count();
        /* @doctrine
        $title = $this->em->createQuery('SELECT a.title FROM '.Article::class.' a WHERE a.id = :id')->setParameters(['id' => $id])->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);
        */
        $title = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->select(fn(Article $a) => $a->title)
            ->first();

        return [$titles, $rows, (int) $count, $title];
    }

    /** @return list<Article> */
    public function byAuthor(Writer ...$authors): array
    {
        /* @doctrine
        $qb = $this->articles();
        $alias = $qb->getRootAliases()[0];
        foreach ($authors as $i => $author) {
            $qb->orWhere("$alias.author = :author$i")->setParameter("author$i", $author);
        }

        return $qb->orderBy("$alias.id")->getQuery()->getResult();
        */
        $query = $this->articles();
        if ([] !== $authors) {
            $query = $query->where(fn(Article $a) => array_any($authors, fn($author) => $a->author === $author));
        }
        return $query->orderBy(fn(Article $a) => $a->id)->toList();
    }

    public function newest(bool $isFeatured): ?string
    {
        /* @doctrine
        $qb = $this->articles()->select('a.subtitle')->orderBy('a.id', 'DESC')->setMaxResults(1);
        if ($isFeatured) {
            $qb->andWhere('a.featured = true');
        }

        return $qb->getQuery()->getSingleScalarResult();
        */
        $query = $this->articles()
            ->orderByDescending(fn(Article $a) => $a->id)
            ->take(1);
        if ($isFeatured) {
            $query = $query->where(fn(Article $a) => $a->featured === true);
        }

        // TODO eyrie: first() returns the first of several results, where getSingleScalarResult() threw a NonUniqueResultException
        return ($query->select(fn(Article $a) => $a->subtitle)->take(1)->toList() ?: throw new NoResultException())[0];
    }

    /** @return list<Article> */
    public function twice(int $views): array
    {
        /* @doctrine
        $qb = $this->articles()->where('a.views >= :views')->setParameter('views', $views)->orderBy('a.id');
        [$views] = [1000];
        $qb->setFirstResult(1)->setMaxResults(2);

        return $views < 1000 ? [] : $qb->getQuery()->getResult();
        */
        $query = $this->articles()
            ->where(fn(Article $a) => $a->views >= $views)
            ->orderBy(fn(Article $a) => $a->id);
        [$views] = [1000];
        $query = $query->skip(1)->take(2);

        return $views < 1000 ? [] : $query->toList();
    }

    public function export(): \Generator
    {
        /* @doctrine
        $query = $this->articles()->orderBy('a.id')->getQuery();
        while (true) {
            foreach ($query->toIterable() as $article) {
                yield $article->title;
            }

            return;
        }
        */
        while (true) {
            foreach ($this->articles()->orderBy(fn(Article $a) => $a->id) as $article) {
                yield $article->title;
            }

            return;
        }
    }
}

/** Queries that other code can change. */
final class Shared
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    private function articles(): QueryBuilder
    {
        // TODO eyrie: the code that calls this method still needs its query builder: the query builder is given to other code
        return $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a');
    }

    /** @return list<Article> */
    public function shared(callable $change): array
    {
        // TODO eyrie: the query builder is given to other code
        $qb = $this->articles();
        $change($qb);

        return $qb->getQuery()->getResult();
    }

    /** @return list<Article> */
    public function same(): array
    {
        // TODO eyrie: the query builder is given to other code
        $qb = $this->articles();
        $other = $qb;
        $other->setMaxResults(1);

        return $qb->getQuery()->getResult();
    }
}

/** Queries that are left to the developer, in whole or in part. */
final class Left
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function selected(bool $withViews): array
    {
        // TODO eyrie: what is selected depends on a condition of the code
        $qb = $this->em->createQueryBuilder()->select('a.title')->from(Article::class, 'a')->orderBy('a.id');
        if ($withViews) {
            $qb->addSelect('a.views');
        }

        return $qb->getQuery()->getArrayResult();
    }

    /** @return list<Article> */
    public function cached(): array
    {
        /* @doctrine
        return $this->em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.id')->enableResultCache(60)->getResult();
        */
        // TODO eyrie: the results are no longer cached: use the cache of the framework
        return $this->db->from(Article::class)
            ->orderBy(fn(Article $a) => $a->id)
            ->toList();
    }

    /** @return list<array<string, mixed>> */
    public function executed(): array
    {
        // TODO eyrie: execute() receives parameters, or reads the results in another form than objects
        return $this->em->createQuery('SELECT a.views FROM '.Article::class.' a ORDER BY a.id')->execute(null, Query::HYDRATE_SCALAR);
    }
}

/** Reads and changes the collections. */
final class Collected
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Database $db)
    {
    }

    /** @return list<mixed> */
    public function numbers(int $id): array
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->include(fn(Article $a) => $a->tags)
            ->first();
        /* @doctrine
        $sum = $article->comments->reduce(static fn (int $sum, Comment $comment) => $sum + (int) $comment->rating, 0);
        */
        $sum = array_reduce($article->comments, static fn (int $sum, Comment $comment) => $sum + (int) $comment->rating, 0);
        /* @doctrine
        $bodies = array_map(static fn (Comment $comment) => $comment->body, array_values($article->comments->slice(1, 2)));
        */
        $bodies = array_map(static fn (Comment $comment) => $comment->body, array_values(array_slice($article->comments, 1, 2, true)));
        /* @doctrine
        $first = $article->comments->first();
        */
        $first = array_first($article->comments) ?? false;

        /* @doctrine
        return [$sum, $bodies, $article->tags->isEmpty(), false === $first ? null : $first->body, $article->comments instanceof Collection, $article->comments->last()->body, $article->tags->isEmpty() ? 'none' : $article->tags->getKeys()];
        */
        return [$sum, $bodies, [] === $article->tags, false === $first ? null : $first->body, is_array($article->comments), (array_last($article->comments) ?? false)->body, [] === $article->tags ? 'none' : array_keys($article->tags)];
    }

    /** @return list<string> */
    public function names(int ...$ids): array
    {
        /* @doctrine
        $names = new ArrayCollection();
        */
        $names = [];
        for ($i = 0; $i < \count($ids); ++$i) {
            /* @doctrine
            $names->add($this->em->find(Writer::class, $ids[$i])->name);
            */
            $names[] = $this->db->from(Writer::class)
                ->where(fn(Writer $w) => $w->id === $ids[$i])
                ->first()->name;
        }
        $name = 'Bob';
        /* @doctrine
        $names->removeElement($name);
        */
        $names = array_values(array_filter($names, static fn($item) => $item !== $name));

        /* @doctrine
        return $names->toArray();
        */
        return $names;
    }

    public function forget(int $id, int $comment): bool
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->first();
        /* @doctrine
        $comment = $this->em->find(Comment::class, $comment);
        */
        $comment = $this->db->from(Comment::class)
            ->where(fn(Comment $c) => $c->id === $comment)
            ->first();
        /* @doctrine
        if ($article->comments->removeElement($comment)) {
            $this->em->flush();

            return true;
        }
        */
        if (array_any($article->comments, static fn(Comment $item) => $item === $comment || isset($item->id, $comment->id) && $item->id === $comment->id)) {
            $article->comments = array_values(array_filter($article->comments, static fn(Comment $item) => !($item === $comment || isset($item->id, $comment->id) && $item->id === $comment->id)));
            // TODO eyrie: no change was found for this flush()
            $this->em->flush();

            return true;
        }

        return false;
    }

    public function test(int $id, \Closure $test): bool
    {
        /* @doctrine
        return $this->em->find(Article::class, $id)->comments->exists($test);
        */
        // TODO eyrie: the closure receives the element first, then its key
        return $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->comments)
            ->first()->comments->exists($test);
    }

    /** @return array{string|null, string|null} */
    public function pair(int $a, int $b): array
    {
        /* @doctrine
        [$first, $second] = [$this->em->find(Article::class, $a), $this->em->find(Article::class, $b)];
        */
        [$first, $second] = [$this->db->from(Article::class)
            ->where(fn(Article $article) => $article->id === $a)
            ->include(fn(Article $a) => $a->author)
            ->first(), $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $b)
            ->include(fn(Article $a) => $a->reviewer)
            ->first()];
        $i = 0;
        while ($i < 1) {
            $names = [$first->author->name, $second->reviewer?->name];
            ++$i;
        }

        return $names;
    }
}

/** @extends Voter<string, Article> */
final class ArticleVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Article;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return $subject instanceof Article && $subject->author->active || $subject instanceof Comment && $subject->article->featured;
    }
}

final class Api extends AbstractController
{
    public function __construct(private readonly Database $db, private readonly SerializerInterface $serializer, private readonly PropertyAccessorInterface $accessor)
    {
    }

    #[Route('/api/{id}')]
    #[IsGranted('view', subject: 'article')]
    public function one(#[\Eyrie\Bridge\Symfony\Attribute\MapEntity(include: ['author'])] Article $article): string
    {
        // TODO eyrie: the relations are read by the serializer, which reads every relation without groups: include() the ones to serialize
        return $this->serializer->serialize($article, 'json');
    }

    #[Route('/api/{id}/check')]
    public function check(int $id): bool
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->author)
            ->first();

        return $this->isGranted('view', $article);
    }

    #[Route('/api/{id}/groups')]
    public function groups(int $id): string
    {
        /* @doctrine
        return $this->serializer->serialize($this->em->find(Article::class, $id), 'json', ['groups' => ['list']]);
        */
        return $this->serializer->serialize($this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->first(), 'json', ['groups' => ['list']]);
    }

    #[Route('/api/{id}/update')]
    public function update(Article $article, string $json): void
    {
        $changes = $this->db->track($article);
        $this->serializer->deserialize($json, Article::class, 'json', [AbstractNormalizer::OBJECT_TO_POPULATE => $article]);
        /* @doctrine
        $this->em->flush();
        */
        $changes->save();
    }

    #[Route('/api/{id}/set')]
    public function set(int $id, string $property, string $value): void
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->first();
        $changes = $this->db->track($article);
        $this->accessor->setValue($article, $property, $value);
        /* @doctrine
        $this->em->flush();
        */
        $changes->save();
    }

    #[Route('/list')]
    public function list(bool $isShort): string
    {
        /* @doctrine
        return $this->renderView($isShort ? 'short.html.twig' : 'long.html.twig', ['articles' => $this->em->getRepository(Article::class)->findAll()]);
        */
        return $this->renderView($isShort ? 'short.html.twig' : 'long.html.twig', ['articles' => $this->db->from(Article::class)
            ->include(fn(Article $a) => $a->author)
            ->include(fn(Article $a) => $a->comments)
            ->include(fn(Article $a) => $a->reviewer)
            ->include(fn(Article $a) => $a->tags)
            ->toList()]);
    }

    public function summary(#[\Eyrie\Bridge\Symfony\Attribute\MapEntity(include: ['author', 'comments', 'tags'])] Article $article): string
    {
        return $this->renderView('show.html.twig', ['article' => $article]).$this->renderView('broken.html.twig', ['article' => $article]);
    }
}

/** What the templates load by themselves. */
#[AsTwigComponent]
final class Latest
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<Article> */
    public function getArticles(): array
    {
        /* @doctrine
        return $this->em->getRepository(Article::class)->findBy([], ['id' => 'DESC'], 3);
        */
        return $this->db->from(Article::class)
            ->orderByDescending(fn(Article $a) => $a->id)
            ->take(3)
            ->include(fn(Article $a) => $a->author)
            ->toList();
    }
}

#[AsTwigComponent('Card', template: 'author.html.twig')]
final class AuthorCard
{
    public Article $article;
}

final class Screens extends AbstractController
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed> */
    #[Route('/home/{id}')]
    #[Template('home.html.twig')]
    public function home(int $id): array
    {
        /* @doctrine
        return ['article' => $this->em->find(Article::class, $id)];
        */
        return ['article' => $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(fn(Article $a) => $a->author)
            ->include(
                fn(Article $a) => $a->comments,
                fn(Comment $c) => $c->article,
            )
            ->include(fn(Article $a) => $a->reviewer)
            ->include(fn(Article $a) => $a->tags)
            ->first()];
    }

    public function sidebar(Article $article): string
    {
        return $article->reviewer->name ?? '';
    }

    #[Route('/topics/{id}')]
    public function topic(int $id, SerializerInterface $serializer): string
    {
        /* @doctrine
        return $serializer->serialize($this->em->find(Topic::class, $id), 'json', ['groups' => 'topic']);
        */
        return $serializer->serialize($this->db->from(Topic::class)
            ->where(fn(Topic $t) => $t->id === $id)
            ->include(fn(Topic $t) => $t->tags)
            ->first(), 'json', ['groups' => 'topic']);
    }

    #[Route('/reference/{id}')]
    public function reference(int $id): string
    {
        /* @doctrine
        $article = $this->em->getReference(Article::class, $id);
        */
        $article = $this->db->reference(Article::class, $id);

        // TODO eyrie: "author" is read from an entity of reference(), which only has its primary key: load it
        return $article->author->name;
    }

    /** @return list<string> */
    #[Route('/callable/{id}')]
    public function callable(int $id): array
    {
        /* @doctrine
        $article = $this->em->find(Article::class, $id);
        */
        $article = $this->db->from(Article::class)
            ->where(fn(Article $a) => $a->id === $id)
            ->include(
                fn(Article $a) => $a->comments,
                fn(Comment $c) => $c->writer,
            )
            ->first();

        /* @doctrine
        return array_map($this->writer(...), $article->comments->toArray());
        */
        return array_map($this->writer(...), $article->comments);
    }

    private function writer(Comment $comment): string
    {
        return $comment->writer->name ?? '';
    }
}
