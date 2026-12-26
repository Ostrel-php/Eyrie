<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);
// The entities of a blog, for Doctrine

namespace Eyrie\Tests\Bridge\Doctrine\Fixtures\Doctrine;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;

#[ORM\Embeddable]
class City
{
    #[ORM\Column]
    public string $name = '';

    #[ORM\Column(nullable: true)]
    public ?string $zip = null;
}

#[ORM\Entity]
#[ORM\Table(name: 'port_writers')]
class Writer
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    public int $id;

    #[ORM\Column]
    public string $name;

    #[ORM\Column(nullable: true, unique: true)]
    public ?string $email = null;

    #[ORM\Column(nullable: true)]
    public ?int $age = null;

    #[ORM\Column]
    public bool $active = true;

    #[ORM\Embedded(columnPrefix: 'city_')]
    public City $city;

    /** @var Collection<int, Article> */
    #[ORM\OneToMany(targetEntity: Article::class, mappedBy: 'author')]
    public Collection $articles;

    public function __construct()
    {
        $this->articles = new ArrayCollection();
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'port_articles')]
class Article
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    public int $id;

    #[ORM\Column]
    public string $title;

    #[ORM\Column(nullable: true)]
    public ?string $subtitle = null;

    #[ORM\Column]
    public Status $status;

    #[ORM\Column(nullable: true)]
    public ?bool $featured = null;

    #[ORM\Column]
    public int $views;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $publishedAt = null;

    #[ORM\ManyToOne(inversedBy: 'articles')]
    #[ORM\JoinColumn(nullable: false)]
    public Writer $author;

    #[ORM\ManyToOne]
    public ?Writer $reviewer = null;

    /** @var Collection<int, Comment> */
    #[ORM\OneToMany(targetEntity: Comment::class, mappedBy: 'article', cascade: ['persist', 'remove'], orphanRemoval: true)]
    public Collection $comments;

    /** @var Collection<int, Tag> */
    #[ORM\ManyToMany(targetEntity: Tag::class, inversedBy: 'articles')]
    #[ORM\JoinTable(name: 'port_article_tags')]
    public Collection $tags;

    public function __construct()
    {
        $this->comments = new ArrayCollection();
        $this->tags = new ArrayCollection();
    }

    public function publish(): void
    {
        $this->status = Status::Published;
        $this->publishedAt = new \DateTimeImmutable('2026-04-01 10:00:00');
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'port_comments')]
class Comment
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    public int $id;

    #[ORM\ManyToOne(inversedBy: 'comments')]
    #[ORM\JoinColumn(nullable: false)]
    public Article $article;

    #[ORM\ManyToOne]
    public ?Writer $writer = null;

    #[ORM\Column]
    public string $body;

    #[ORM\Column(nullable: true)]
    public ?int $rating = null;
}

#[ORM\Entity]
#[ORM\Table(name: 'port_tags')]
class Tag
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    public int $id;

    #[ORM\Column]
    public string $name;

    /** @var Collection<int, Article> */
    #[ORM\ManyToMany(targetEntity: Article::class, mappedBy: 'tags')]
    public Collection $articles;

    public function __construct()
    {
        $this->articles = new ArrayCollection();
    }
}
