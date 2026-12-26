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
use Doctrine\Persistence\ManagerRegistry;
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use Eyrie\Database;
use Eyrie\FindsEntities;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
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
