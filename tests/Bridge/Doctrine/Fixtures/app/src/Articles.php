<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Ported;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Ported\Entity\Article;
use Ported\Entity\Writer;
use Twig\Environment;

class Articles
{
    public function __construct(private EntityManagerInterface $em, private Environment $twig)
    {
    }

    public function show(int $id): string
    {
        return $this->twig->render('article.html.twig', ['article' => $this->em->find(Article::class, $id)]);
    }

    public function rename(int $id, string $title): void
    {
        $article = $this->em->find(Article::class, $id) ?? throw new \RuntimeException('No article');
        $article->setTitle($title);
        try {
            $this->em->flush();
        } catch (OptimisticLockException $e) {
            throw new \RuntimeException('Changed by someone else', previous: $e);
        }
    }

    /** @return list<string|null> */
    public function titlesOf(int $id): array
    {
        // nothing gives the type of the result
        $writer = $this->em->createQueryBuilder()->select('w')->from(Writer::class, 'w')
            ->where('w.id = :id')->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult();

        return null === $writer ? [] : $writer->getArticles()->map(static fn (Article $a) => $a->getTitle())->getValues();
    }

    public function version(): string
    {
        return $this->em->getConnection()->getServerVersion();
    }
}
