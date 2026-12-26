<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);
// The same entities, for Eyrie

namespace Eyrie\Tests\Bridge\Doctrine\Fixtures\Eyrie;

use Eyrie\Mapping\Entity;
use Eyrie\Mapping\LinkedBy;
use Eyrie\Mapping\ReferencedBy;
use Eyrie\Mapping\Unique;
use Eyrie\Mapping\ValueObject;
use Eyrie\Tests\Bridge\Doctrine\Fixtures\Status;

final class City
{
    public function __construct(public string $name, public ?string $zip = null)
    {
    }
}

#[Entity(table: 'port_writers')]
final class Writer
{
    public int $id;
    public string $name;
    #[Unique]
    public ?string $email = null;
    public ?int $age = null;
    public bool $active = true;
    #[ValueObject]
    public City $city;
    /** @var list<Article> */
    #[ReferencedBy(Article::class, 'author')]
    public array $articles;
}

#[Entity(table: 'port_articles')]
final class Article
{
    public int $id;
    public string $title;
    public ?string $subtitle = null;
    public Status $status;
    public ?bool $featured = null;
    public int $views;
    public ?\DateTimeImmutable $publishedAt = null;
    public Writer $author;
    public ?Writer $reviewer = null;
    /** @var list<Comment> */
    #[ReferencedBy(Comment::class, 'article')]
    public array $comments;
    /** @var list<Tag> */
    #[LinkedBy(Tag::class, table: 'port_article_tags')]
    public array $tags;

    public function __construct()
    {
        $this->comments = [];
        $this->tags = [];
    }

    public function publish(): void
    {
        $this->status = Status::Published;
        $this->publishedAt = new \DateTimeImmutable('2026-04-01 10:00:00');
    }
}

#[Entity(table: 'port_comments')]
final class Comment
{
    public int $id;
    public Article $article;
    public ?Writer $writer = null;
    public string $body;
    public ?int $rating = null;
}

#[Entity(table: 'port_tags')]
final class Tag
{
    public int $id;
    public string $name;
    /** @var list<Article> */
    #[LinkedBy(Article::class, table: 'port_article_tags')]
    public array $articles;
}
