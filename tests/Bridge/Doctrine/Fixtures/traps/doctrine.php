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
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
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
#[UniqueEntity(message: 'Already used', fields: ['name'])]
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

/** The queries of a list, built in many ways. */
final class Listing
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    private function articles(): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a');
    }

    /** @return list<Writer> */
    public function writers(int ...$ids): array
    {
        return $this->em->getRepository(Writer::class)->findBy(['id' => $ids], ['id' => 'ASC']);
    }

    /** @return list<Article> */
    public function sorted(string $sort): array
    {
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
    }

    /** @return list<Article> */
    public function filtered(?string $title, ?int $views): array
    {
        $qb = $this->articles()->orderBy('a.id');
        if (null !== $title) {
            $qb->andWhere($qb->expr()->orX($qb->expr()->like('a.title', ':title'), $qb->expr()->isNull('a.subtitle')))->setParameter('title', "%$title%");
        } elseif (null !== $views) {
            $qb->andWhere($qb->expr()->gte('a.views', $qb->createNamedParameter($views)));
        } else {
            $qb->setMaxResults(2);
        }

        return $qb->getQuery()->getResult();
    }

    /** @return list<mixed> */
    public function hydrated(int $id): array
    {
        $titles = $this->em->createQuery('SELECT a.title FROM '.Article::class.' a ORDER BY a.id')->getResult(Query::HYDRATE_SCALAR_COLUMN);
        $rows = $this->em->createQuery('SELECT a.title, a.views FROM '.Article::class.' a ORDER BY a.id')->getResult(Query::HYDRATE_ARRAY);
        $count = $this->em->createQuery('SELECT COUNT(a.id) FROM '.Article::class.' a')->getResult(Query::HYDRATE_SINGLE_SCALAR);
        $title = $this->em->createQuery('SELECT a.title FROM '.Article::class.' a WHERE a.id = :id')->setParameters(['id' => $id])->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);

        return [$titles, $rows, (int) $count, $title];
    }

    /** @return list<Article> */
    public function byAuthor(Writer ...$authors): array
    {
        $qb = $this->articles();
        $alias = $qb->getRootAliases()[0];
        foreach ($authors as $i => $author) {
            $qb->orWhere("$alias.author = :author$i")->setParameter("author$i", $author);
        }

        return $qb->orderBy("$alias.id")->getQuery()->getResult();
    }

    public function newest(bool $isFeatured): ?string
    {
        $qb = $this->articles()->select('a.subtitle')->orderBy('a.id', 'DESC')->setMaxResults(1);
        if ($isFeatured) {
            $qb->andWhere('a.featured = true');
        }

        return $qb->getQuery()->getSingleScalarResult();
    }

    /** @return list<Article> */
    public function twice(int $views): array
    {
        $qb = $this->articles()->where('a.views >= :views')->setParameter('views', $views)->orderBy('a.id');
        [$views] = [1000];
        $qb->setFirstResult(1)->setMaxResults(2);

        return $views < 1000 ? [] : $qb->getQuery()->getResult();
    }

    public function export(): \Generator
    {
        $query = $this->articles()->orderBy('a.id')->getQuery();
        while (true) {
            foreach ($query->toIterable() as $article) {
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
        return $this->em->createQueryBuilder()->select('a')->from(Article::class, 'a');
    }

    /** @return list<Article> */
    public function shared(callable $change): array
    {
        $qb = $this->articles();
        $change($qb);

        return $qb->getQuery()->getResult();
    }

    /** @return list<Article> */
    public function same(): array
    {
        $qb = $this->articles();
        $other = $qb;
        $other->setMaxResults(1);

        return $qb->getQuery()->getResult();
    }
}

/** Queries that are left to the developer, in whole or in part. */
final class Left
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<array<string, mixed>> */
    public function selected(bool $withViews): array
    {
        $qb = $this->em->createQueryBuilder()->select('a.title')->from(Article::class, 'a')->orderBy('a.id');
        if ($withViews) {
            $qb->addSelect('a.views');
        }

        return $qb->getQuery()->getArrayResult();
    }

    /** @return list<Article> */
    public function cached(): array
    {
        return $this->em->createQuery('SELECT a FROM '.Article::class.' a ORDER BY a.id')->enableResultCache(60)->getResult();
    }

    /** @return list<array<string, mixed>> */
    public function executed(): array
    {
        return $this->em->createQuery('SELECT a.views FROM '.Article::class.' a ORDER BY a.id')->execute(null, Query::HYDRATE_SCALAR);
    }
}

/** Reads and changes the collections. */
final class Collected
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<mixed> */
    public function numbers(int $id): array
    {
        $article = $this->em->find(Article::class, $id);
        $sum = $article->comments->reduce(static fn (int $sum, Comment $comment) => $sum + (int) $comment->rating, 0);
        $bodies = array_map(static fn (Comment $comment) => $comment->body, array_values($article->comments->slice(1, 2)));
        $first = $article->comments->first();

        return [$sum, $bodies, $article->tags->isEmpty(), false === $first ? null : $first->body, $article->comments instanceof Collection, $article->comments->last()->body, $article->tags->isEmpty() ? 'none' : $article->tags->getKeys()];
    }

    /** @return list<string> */
    public function names(int ...$ids): array
    {
        $names = new ArrayCollection();
        for ($i = 0; $i < \count($ids); ++$i) {
            $names->add($this->em->find(Writer::class, $ids[$i])->name);
        }
        $name = 'Bob';
        $names->removeElement($name);

        return $names->toArray();
    }

    public function forget(int $id, int $comment): bool
    {
        $article = $this->em->find(Article::class, $id);
        $comment = $this->em->find(Comment::class, $comment);
        if ($article->comments->removeElement($comment)) {
            $this->em->flush();

            return true;
        }

        return false;
    }

    public function test(int $id, \Closure $test): bool
    {
        return $this->em->find(Article::class, $id)->comments->exists($test);
    }

    /** @return array{string|null, string|null} */
    public function pair(int $a, int $b): array
    {
        [$first, $second] = [$this->em->find(Article::class, $a), $this->em->find(Article::class, $b)];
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
    public function __construct(private readonly EntityManagerInterface $em, private readonly SerializerInterface $serializer, private readonly PropertyAccessorInterface $accessor)
    {
    }

    #[Route('/api/{id}')]
    #[IsGranted('view', subject: 'article')]
    public function one(Article $article): string
    {
        return $this->serializer->serialize($article, 'json');
    }

    #[Route('/api/{id}/check')]
    public function check(int $id): bool
    {
        $article = $this->em->find(Article::class, $id);

        return $this->isGranted('view', $article);
    }

    #[Route('/api/{id}/groups')]
    public function groups(int $id): string
    {
        return $this->serializer->serialize($this->em->find(Article::class, $id), 'json', ['groups' => ['list']]);
    }

    #[Route('/api/{id}/update')]
    public function update(Article $article, string $json): void
    {
        $this->serializer->deserialize($json, Article::class, 'json', [AbstractNormalizer::OBJECT_TO_POPULATE => $article]);
        $this->em->flush();
    }

    #[Route('/api/{id}/set')]
    public function set(int $id, string $property, string $value): void
    {
        $article = $this->em->find(Article::class, $id);
        $this->accessor->setValue($article, $property, $value);
        $this->em->flush();
    }

    #[Route('/list')]
    public function list(bool $isShort): string
    {
        return $this->renderView($isShort ? 'short.html.twig' : 'long.html.twig', ['articles' => $this->em->getRepository(Article::class)->findAll()]);
    }

    public function summary(Article $article): string
    {
        return $this->renderView('show.html.twig', ['article' => $article]).$this->renderView('broken.html.twig', ['article' => $article]);
    }
}

/** What the templates load by themselves. */
#[AsTwigComponent]
final class Latest
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<Article> */
    public function getArticles(): array
    {
        return $this->em->getRepository(Article::class)->findBy([], ['id' => 'DESC'], 3);
    }
}

#[AsTwigComponent('Card', template: 'author.html.twig')]
final class AuthorCard
{
    public Article $article;
}

final class Screens extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return array<string, mixed> */
    #[Route('/home/{id}')]
    #[Template('home.html.twig')]
    public function home(int $id): array
    {
        return ['article' => $this->em->find(Article::class, $id)];
    }

    public function sidebar(Article $article): string
    {
        return $article->reviewer->name ?? '';
    }

    #[Route('/topics/{id}')]
    public function topic(int $id, SerializerInterface $serializer): string
    {
        return $serializer->serialize($this->em->find(Topic::class, $id), 'json', ['groups' => 'topic']);
    }

    #[Route('/reference/{id}')]
    public function reference(int $id): string
    {
        $article = $this->em->getReference(Article::class, $id);

        return $article->author->name;
    }

    /** @return list<string> */
    #[Route('/callable/{id}')]
    public function callable(int $id): array
    {
        $article = $this->em->find(Article::class, $id);

        return array_map($this->writer(...), $article->comments->toArray());
    }

    private function writer(Comment $comment): string
    {
        return $comment->writer->name ?? '';
    }
}
