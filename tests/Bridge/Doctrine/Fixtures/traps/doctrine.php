<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// Code whose conversion could lose something in silence: eyrie.php is what the port makes of it

namespace Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Persistence\ManagerRegistry;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

#[ORM\Entity]
#[ORM\Table(name: 'port_tags')]
#[UniqueEntity(message: 'Already used', fields: ['name'])]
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
        $this->tags = new ArrayCollection();
        $this->writers = new ArrayCollection();
    }

    public function label(): string
    {
        return $this->name ?: 'draft';
    }

    public function title(): string|null
    {
        return $this->name;
    }

    public function isNamed(string $name): bool
    {
        if ($this->name) {
            return $this->name === $name;
        }

        return $this->name && '' !== $name;
    }

    public function heading(): string
    {
        return '# '.$this->name;
    }

    public function forget(string $prefix): void
    {
        foreach ($this->tags as $i => $tag) {
            if (str_starts_with($tag->name, $prefix)) {
                $this->tags->remove($i);
            }
        }
    }

    public function removeWriter(Writer $writer): void
    {
        $this->writers->removeElement($writer);
    }
}

/** @extends EntityRepository<Writer> */
class PeopleRepository extends EntityRepository
{
    /** @return list<Writer> */
    public function active(): array
    {
        return $this->createQueryBuilder('w')->where('w.active = true')->orderBy('w.id')->getQuery()->getResult();
    }

    public function table(): string
    {
        return $this->getClassMetadata()->getTableName();
    }
}

/** @extends EntityRepository<Tag> */
class TagRepository extends EntityRepository
{
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, $em->getClassMetadata(Tag::class));
    }

    /** @return list<Tag> */
    public function sorted(): array
    {
        return $this->createQueryBuilder('t')->orderBy('t.name')->getQuery()->getResult();
    }
}

/** @extends EntityRepository<Comment> */
class CommentRepository extends EntityRepository
{
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, $em->getClassMetadata(Comment::class));
    }

    /** @return list<Comment> */
    public function rated(): array
    {
        return $this->createQueryBuilder('c')->where('c.rating IS NOT NULL')->orderBy('c.id')->getQuery()->getResult();
    }
}

/** Reads the articles. */
final class Reader
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly TagRepository $tags, private readonly CommentRepository $comments)
    {
    }

    /** @return list<Comment> */
    public function spam(): array
    {
        return $this->comments->findBy(criteria: ['body' => 'Spam'], limit: 5);
    }

    public function lockedComment(int $id): ?Comment
    {
        return $this->comments->find($id, LockMode::PESSIMISTIC_WRITE);
    }

    /** @return Collection<int, Tag> */
    public function matching(): Collection
    {
        return $this->tags->matching(Criteria::create()->setMaxResults(1));
    }

    public function subtitle(int $id): ?string
    {
        return $this->em->createQuery('SELECT a.subtitle FROM '.Article::class.' a WHERE a.id = :id')->setParameter('id', $id)->getSingleScalarResult();
    }

    /** @return list<int> */
    public function ratings(int $id): array
    {
        $article = $this->em->find(Article::class, $id);
        $rated = $article->comments->filter(static fn (Comment $comment) => null !== $comment->rating && $comment->rating < 5);

        return array_map(static fn (Comment $comment) => (int) $comment->rating, $rated->getValues());
    }

    /**
     * @param list<Status> $all
     *
     * @return list<Article>
     */
    public function byStatus(Status $status, array $all, array &$labels): array
    {
        $qb = $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a')->where('a.status = :status')->orderBy('a.id');
        $qb->setParameter('status', $status);
        foreach ($all as $status) {
            $labels[] = $status->value;
        }

        return $qb->getQuery()->getResult();
    }

    /** @return list<Article> */
    public function of(mixed $author): array
    {
        return $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a')->where('a.author = :author')->setParameter('author', $author)->getQuery()->getResult();
    }

    public function others(int $id): int
    {
        $writer = $this->em->find(Writer::class, $id);
        $new = new Article();
        $others = 0;
        foreach ($writer->articles as $article) {
            if ($article !== $new) {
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
        return $this->doctrine->getManager('replica')->getRepository(Article::class)->findAll();
    }

    public function archive(Article $article): void
    {
        $this->archive->persist($article);
        $this->archive->flush();
    }
}

/** Writes the articles in several steps. */
final class Steps
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @param list<int> $ids */
    public function batch(array $ids): void
    {
        foreach ($ids as $id) {
            $article = $this->em->find(Article::class, $id);
            $article->views = 1;
            $this->em->flush();
        }
        $this->done(fn () => $this->em->clear());
    }

    private function done(callable $then): void
    {
        $then();
    }

    public function vendor(Writer $author, callable $change): void
    {
        $article = $this->article($author);
        $this->em->persist($article);
        $this->em->flush();
        $change($article);
        $this->em->flush();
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
        $article = $this->em->find(Article::class, $id);
        foreach ($article->comments as $comment) {
            if (0 === $ratings[$comment->id]) {
                $this->em->remove($comment);
            } else {
                $comment->rating = $ratings[$comment->id];
            }
        }
        $this->em->flush();
    }

    public function number(Article $article): void
    {
        $this->em->persist($article);
        $this->em->flush();
        $article->subtitle = 0 < $article->id ? 'numbered' : null;
        $this->em->flush();
    }

    public function count(int $id): void
    {
        $this->em->wrapInTransaction(function () use ($id): void {
            $article = $this->em->find(Article::class, $id);
            ++$article->views;
            if ($article->views < 100) {
                return;
            }
            $article->featured = true;
        });
    }

    public function check(int $id): void
    {
        $this->em->wrapInTransaction(function () use ($id): void {
            $article = $this->em->find(Article::class, $id);
            if ($article->views < 10) {
                return;
            }
            ++$article->views;
        });
    }

    public function commented(Article $article, string $body): void
    {
        $comment = new Comment();
        $comment->article = $article;
        $comment->body = $body;
        $article->comments->add($comment);
        $this->em->persist($article);
        $this->em->flush();
    }
}

final class Controller extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Environment $twig)
    {
    }

    #[Route('/{slug}')]
    public function show(#[MapEntity(expr: 'repository.findOneBySlug(slug)')] Article $article): string
    {
        return $this->twig->render('show.html.twig', ['article' => $article]);
    }

    #[Route('/{id}/edit')]
    public function edit(Article $article, object $request, bool $isDraft): string
    {
        $form = $this->createForm(ArticleType::class, $article);
        $form->handleRequest($request);
        if ($isDraft) {
            $this->em->flush();

            return 'draft';
        }
        $this->em->flush();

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
