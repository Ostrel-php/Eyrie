<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Ported;

use Doctrine\ORM\EntityRepository;
use Ported\Entity\Article;

/** @extends EntityRepository<Article> */
class ArticleRepository extends EntityRepository
{
    /** @return list<Article> */
    public function titled(string $title): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.title = :title')
            ->setParameter('title', $title)
            ->orderBy('a.id', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
