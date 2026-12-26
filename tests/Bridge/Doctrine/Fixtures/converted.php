<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Eyrie\Bridge\Doctrine\ParameterType;

// The DQL, its parameters, the code of Eyrie, the method that runs it, what is left to check, then the first row and the limit
return [
    'all' => [
        'SELECT a FROM Article a',
        [],
        '$db->from(Article::class)->toList()',
    ],
    'field' => [
        "SELECT a FROM Article a WHERE a.views > :min AND a.title <> 'Old'",
        ['min' => ['$min', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views > $min && $a->title !== \'Old\')->toList()',
    ],
    'positional' => [
        'SELECT a FROM Article a WHERE a.views > ?1 ORDER BY a.views DESC, a.id',
        [1 => ['$min', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views > $min)->orderByDescending(fn(Article $a) => $a->views)->orderBy(fn(Article $a) => $a->id)->toList()',
    ],
    'or and' => [
        'SELECT a FROM Article a WHERE a.views < 10 OR (a.views >= 40 AND a.id <> 5)',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views < 10 || $a->views >= 40 && $a->id !== 5)->toList()',
    ],
    'not' => [
        "SELECT a FROM Article a WHERE NOT (a.views < 10 OR a.subtitle = 'in PHP')",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views >= 10 && ($a->subtitle !== null && $a->subtitle !== \'in PHP\'))->toList()',
    ],
    'enum' => [
        'SELECT a FROM Article a WHERE a.status = :status',
        ['status' => ['$status', ParameterType::Enum]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->status === $status)->toList()',
    ],
    'enum text' => [
        "SELECT a FROM Article a WHERE a.status = :status OR a.status = 'draft'",
        ['status' => ['$text', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->status === Status::from($text) || $a->status === Status::Draft)->toList()',
    ],
    'enum list' => [
        'SELECT a FROM Article a WHERE a.status IN (:list)',
        ['list' => ['$texts', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => in_array($a->status, array_map(Status::from(...), $texts), true))->toList()',
    ],
    'literal list' => [
        "SELECT a FROM Article a WHERE a.status IN ('draft', 'archived') AND a.id IN (1, 2, 3)",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => in_array($a->status, [Status::Draft, Status::Archived], true) && in_array($a->id, [1, 2, 3], true))->toList()',
    ],
    'boolean' => [
        'SELECT w FROM Writer w WHERE w.active = true',
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->active)->toList()',
    ],
    'boolean false' => [
        'SELECT w FROM Writer w WHERE w.active <> true OR w.active = false',
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => !$w->active || !$w->active)->toList()',
    ],
    'nullable boolean' => [
        'SELECT a FROM Article a WHERE a.featured = false',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->featured === false)->toList()',
    ],
    'nullable boolean not true' => [
        'SELECT a FROM Article a WHERE a.featured <> true',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->featured === false)->toList()',
    ],
    'different from a value' => [
        'SELECT a FROM Article a WHERE a.subtitle <> :text',
        ['text' => ["'in PHP'", ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->subtitle !== null && $a->subtitle !== \'in PHP\')->toList()',
    ],
    'different or null' => [
        'SELECT a FROM Article a WHERE a.subtitle <> :none OR a.id = 1',
        ['none' => ['$none', ParameterType::Scalar, true]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->subtitle !== null && $none !== null && $a->subtitle !== $none || $a->id === 1)->toList()',
    ],
    'equal to a variable that can be null' => [
        'SELECT a FROM Article a WHERE a.subtitle = :none OR a.id = 2',
        ['none' => ['$none', ParameterType::Scalar, true]],
        '$db->from(Article::class)->where(fn(Article $a) => $none !== null && $a->subtitle === $none || $a->id === 2)->toList()',
    ],
    'is null' => [
        'SELECT a FROM Article a WHERE a.subtitle IS NULL AND a.publishedAt IS NOT NULL',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->subtitle === null && $a->publishedAt !== null)->toList()',
    ],
    'relation is null' => [
        'SELECT a FROM Article a WHERE a.reviewer IS NULL',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer === null)->toList()',
    ],
    'between' => [
        'SELECT a FROM Article a WHERE a.views BETWEEN 5 AND 40',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views >= 5 && $a->views <= 40)->toList()',
    ],
    'not between' => [
        'SELECT a FROM Article a WHERE a.views NOT BETWEEN 5 AND 40',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views < 5 || $a->views > 40)->toList()',
    ],
    'date' => [
        "SELECT a FROM Article a WHERE a.publishedAt > :date OR a.publishedAt < '2026-01-01'",
        ['date' => ['$date']],
        '$db->from(Article::class)->where(fn(Article $a) => $a->publishedAt > $date || $a->publishedAt < new \\DateTimeImmutable(\'2026-01-01\'))->toList()',
    ],
    'not in' => [
        'SELECT w FROM Writer w WHERE w.age NOT IN (:ids)',
        ['ids' => ['[17, 52]', ParameterType::Scalar]],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->age !== null && !in_array($w->age, [17, 52], true))->toList()',
    ],
    'like' => [
        'SELECT a FROM Article a WHERE a.subtitle LIKE :q',
        ['q' => ['\'%\'.$search.\'%\'', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => str_contains($a->subtitle, $search))->toList()',
        'getResult', ['"%" and "_" in the value of a LIKE are now plain characters'],
    ],
    'like interpolated' => [
        'SELECT a FROM Article a WHERE a.title LIKE :q',
        ['q' => ['"{$first}%"', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => str_starts_with($a->title, $first))->toList()',
        'getResult', ['"%" and "_" in the value of a LIKE are now plain characters'],
    ],
    'like escaped' => [
        'SELECT a FROM Article a WHERE LOWER(a.title) LIKE :q',
        ['q' => ['addcslashes($start, \'%_\').\'%\'', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => str_starts_with(mb_strtolower($a->title), $start))->toList()',
    ],
    'like literal' => [
        "SELECT w FROM Writer w WHERE w.email LIKE '%@example.com' AND w.name LIKE 'A%'",
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => str_ends_with($w->email, \'@example.com\') && str_starts_with($w->name, \'A\'))->toList()',
    ],
    'not like' => [
        "SELECT a FROM Article a WHERE a.subtitle NOT LIKE '%PHP%'",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->subtitle !== null && !str_contains($a->subtitle, \'PHP\'))->toList()',
    ],
    'like concat' => [
        "SELECT a FROM Article a WHERE a.subtitle LIKE CONCAT(:q, '%')",
        ['q' => ['$search', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => str_starts_with($a->subtitle, $search))->toList()',
        'getResult', ['"%" and "_" in the value of a LIKE are now plain characters'],
    ],
    'path' => [
        'SELECT a FROM Article a JOIN a.author w WHERE w.name = :name',
        ['name' => ['$name', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->author->name === $name)->toList()',
    ],
    'missing relation' => [
        'SELECT a FROM Article a LEFT JOIN a.reviewer r WHERE r.name = :name',
        ['name' => ["'Bob'", ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer?->name === \'Bob\')->toList()',
    ],
    'missing relation, different' => [
        'SELECT a FROM Article a LEFT JOIN a.reviewer r WHERE r.name <> :name',
        ['name' => ["'Bob'", ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer?->name !== null && $a->reviewer?->name !== \'Bob\')->toList()',
    ],
    'missing relation, null' => [
        "SELECT a FROM Article a LEFT JOIN a.reviewer r WHERE r.id IS NULL OR r.name = 'Ada'",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer?->id === null || $a->reviewer?->name === \'Ada\')->toList()',
    ],
    'inner join of a nullable relation' => [
        'SELECT a FROM Article a JOIN a.reviewer r',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer !== null)->toList()',
    ],
    'inner join with a condition' => [
        'SELECT a FROM Article a JOIN a.reviewer r WITH r.age IS NULL',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer !== null && $a->reviewer?->age === null)->toList()',
    ],
    'embedded' => [
        "SELECT w FROM Writer w WHERE w.city.name = 'London' AND w.city.zip IS NOT NULL",
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->city->name === \'London\' && $w->city->zip !== null)->toList()',
    ],
    'entity' => [
        'SELECT a FROM Article a WHERE a.author = :writer',
        ['writer' => ['$writer', ParameterType::Entity]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->author === $writer)->toList()',
    ],
    'entity by its identifier' => [
        'SELECT a FROM Article a WHERE a.author = :id',
        ['id' => ['1', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->author->id === 1)->toList()',
    ],
    'entity of an unknown type' => [
        'SELECT a FROM Article a WHERE a.reviewer = :writer',
        ['writer' => ['$writer']],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer === $writer)->toList()',
        'getResult',
        ['the parameter compared with "reviewer" is read as an entity: compare the identifier of the relation if it is one'],
    ],
    'single value that can be null' => [
        'SELECT a.subtitle FROM Article a WHERE a.id = 1',
        [],
        '($db->from(Article::class)->where(fn(Article $a) => $a->id === 1)->select(fn(Article $a) => $a->subtitle)->take(1)->toList() ?: throw new \Doctrine\ORM\NoResultException())[0]',
        'getSingleScalarResult',
    ],
    'identifier of an entity' => [
        'SELECT w FROM Writer w WHERE w.id = :writer',
        ['writer' => ['$writer', ParameterType::Entity]],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->id === $writer->id)->toList()',
    ],
    'root compared with an entity' => [
        'SELECT w FROM Writer w WHERE w <> :writer',
        ['writer' => ['$writer', ParameterType::Entity]],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->id !== $writer->id)->toList()',
    ],
    'IDENTITY' => [
        'SELECT a FROM Article a WHERE IDENTITY(a.author) IN (:ids) AND IDENTITY(a.reviewer) = 2',
        ['ids' => ['$ids', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => in_array($a->author->id, $ids, true) && $a->reviewer?->id === 2)->toList()',
    ],
    'entities' => [
        'SELECT a FROM Article a WHERE a.author IN (:ids)',
        ['ids' => ['$ids', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => in_array($a->author, $ids, true))->toList()',
    ],
    'member' => [
        'SELECT a FROM Article a WHERE :tag MEMBER OF a.tags',
        ['tag' => ['$tag', ParameterType::Entity]],
        '$db->from(Article::class)->where(fn(Article $a) => array_any($a->tags, fn(Tag $member) => $member->id === $tag->id))->toList()',
    ],
    'not member' => [
        'SELECT a FROM Article a WHERE :tag NOT MEMBER OF a.tags',
        ['tag' => ['1', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => !array_any($a->tags, fn(Tag $tag) => $tag->id === 1))->toList()',
    ],
    'empty' => [
        'SELECT a FROM Article a WHERE a.comments IS EMPTY',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => count($a->comments) === 0)->toList()',
    ],
    'not empty' => [
        'SELECT a FROM Article a WHERE a.comments IS NOT EMPTY AND SIZE(a.tags) >= 1',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => count($a->comments) > 0 && count($a->tags) >= 1)->toList()',
    ],
    'joined collection' => [
        "SELECT a FROM Article a JOIN a.tags t WHERE t.name = 'php' AND a.views > 50",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views > 50 && array_any($a->tags, fn(Tag $t) => $t->name === \'php\'))->toList()',
    ],
    'joined collection without condition' => [
        'SELECT a FROM Article a JOIN a.comments c',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => count($a->comments) > 0)->toList()',
    ],
    'two conditions on the same entity' => [
        "SELECT a FROM Article a JOIN a.comments c WHERE c.rating > 3 AND c.body = 'Nice'",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => array_any($a->comments, fn(Comment $c) => $c->rating > 3 && $c->body === \'Nice\'))->toList()',
    ],
    'left joined collection' => [
        "SELECT a FROM Article a LEFT JOIN a.tags t WHERE t.name = 'sql'",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => array_any($a->tags, fn(Tag $t) => $t->name === \'sql\'))->toList()',
    ],
    'left join without row' => [
        'SELECT a FROM Article a LEFT JOIN a.comments c WHERE c.id IS NULL',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => count($a->comments) === 0)->toList()',
    ],
    'left join without row, with a condition' => [
        'SELECT a FROM Article a LEFT JOIN a.comments c WITH c.rating > 3 WHERE c IS NULL',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => !array_any($a->comments, fn(Comment $c) => $c->rating > 3))->toList()',
    ],
    'search in both' => [
        "SELECT a FROM Article a LEFT JOIN a.tags t LEFT JOIN a.comments c WHERE a.title LIKE 'Dr%' OR t.name = 'sql' OR c.body = 'Old'",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => str_starts_with($a->title, \'Dr\') || array_any($a->tags, fn(Tag $t) => $t->name === \'sql\') || array_any($a->comments, fn(Comment $c) => $c->body === \'Old\'))->toList()',
    ],
    'search in an inner join' => [
        "SELECT a FROM Article a JOIN a.comments c WHERE a.title LIKE 'Dr%' OR c.body = 'Old'",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => array_any($a->comments, fn(Comment $c) => str_starts_with($a->title, \'Dr\') || $c->body === \'Old\'))->toList()',
    ],
    'nested collections' => [
        "SELECT w FROM Writer w JOIN w.articles a JOIN a.tags t WHERE t.name = 'php' AND a.views > 50 AND w.active = true",
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->active && array_any($w->articles, fn(Article $a) => $a->views > 50 && array_any($a->tags, fn(Tag $t) => $t->name === \'php\')))->toList()',
    ],
    'through a collection' => [
        "SELECT a FROM Article a JOIN a.comments c JOIN c.writer w WHERE w.name = 'Ada'",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => array_any($a->comments, fn(Comment $c) => $c->writer?->name === \'Ada\'))->toList()',
    ],
    'joined class' => [
        'SELECT w FROM Writer w JOIN Comment c WITH c.writer = w WHERE c.rating > 3',
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => $db->from(Comment::class)->any(fn(Comment $c) => $c->writer?->id === $w->id && $c->rating > 3))->toList()',
    ],
    'fetch' => [
        'SELECT a, w, r FROM Article a JOIN a.author w LEFT JOIN a.reviewer r ORDER BY a.id',
        [],
        '$db->from(Article::class)->include(fn(Article $a) => [$a->author, $a->reviewer])->orderBy(fn(Article $a) => $a->id)->toList()',
    ],
    'fetch a collection' => [
        'SELECT a, c FROM Article a LEFT JOIN a.comments c ORDER BY a.id, c.id',
        [],
        '$db->from(Article::class)->include(fn(Article $a) => $a->comments)->orderBy(fn(Article $a) => $a->id)->toList()',
    ],
    'fetch a part' => [
        'SELECT a, c FROM Article a JOIN a.comments c WHERE c.rating > 3 ORDER BY a.id',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => array_any($a->comments, fn(Comment $c) => $c->rating > 3))->include(fn(Article $a) => array_filter($a->comments, fn(Comment $c) => $c->rating > 3))->orderBy(fn(Article $a) => $a->id)->toList()',
    ],
    'fetch with a condition' => [
        'SELECT a, c FROM Article a LEFT JOIN a.comments c WITH c.rating > 3 ORDER BY a.id',
        [],
        '$db->from(Article::class)->include(fn(Article $a) => array_filter($a->comments, fn(Comment $c) => $c->rating > 3))->orderBy(fn(Article $a) => $a->id)->toList()',
    ],
    'fetch deeper' => [
        'SELECT w, a, c, cw, t FROM Writer w LEFT JOIN w.articles a LEFT JOIN a.comments c LEFT JOIN c.writer cw LEFT JOIN a.tags t ORDER BY w.id',
        [],
        '$db->from(Writer::class)->include(fn(Writer $w) => $w->articles, fn(Article $a) => $a->comments, fn(Comment $c) => $c->writer)->include(fn(Writer $w) => $w->articles, fn(Article $a) => $a->tags)->orderBy(fn(Writer $w) => $w->id)->toList()',
    ],
    'fetch sorted' => [
        'SELECT a, c FROM Article a LEFT JOIN a.comments c ORDER BY a.id, c.body',
        [],
        '$db->from(Article::class)->include(fn(Article $a) => $a->comments)->orderBy(fn(Article $a) => $a->id)->toList()',
        'getResult', ['the collection "comments" is no longer sorted by the query: give it an orderBy: in its attribute'],
    ],
    'page' => [
        'SELECT a FROM Article a ORDER BY a.views DESC, a.id DESC',
        [],
        '$db->from(Article::class)->orderByDescending(fn(Article $a) => $a->views)->orderByDescending(fn(Article $a) => $a->id)->skip(1)->take(2)->toList()',
        'getResult', [], 1, 2,
    ],
    'page of a joined collection' => [
        'SELECT a FROM Article a JOIN a.author w WHERE w.active = true ORDER BY a.id',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->author->active)->orderBy(fn(Article $a) => $a->id)->take(2)->toList()',
        'getResult', [], null, 2,
    ],
    'one' => [
        'SELECT a FROM Article a WHERE a.id = :id',
        ['id' => ['$a', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $article) => $article->id === $a)->first()',
        'getOneOrNullResult',
    ],
    'one of a unique column' => [
        "SELECT w FROM Writer w WHERE w.email = 'ada@example.com'",
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->email === \'ada@example.com\')->first()',
        'getOneOrNullResult',
    ],
    'one of several' => [
        "SELECT w FROM Writer w WHERE w.name = 'Ada'",
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => $w->name === \'Ada\')->first()',
        'getOneOrNullResult', ['first() returns the first of several results, where getOneOrNullResult() threw a NonUniqueResultException'],
    ],
    'single' => [
        'SELECT a FROM Article a WHERE a.id = 1',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->id === 1)->first() ?? throw new \\Doctrine\\ORM\\NoResultException()',
        'getSingleResult',
    ],
    'values' => [
        'SELECT a.id, a.title AS label, UPPER(a.title) FROM Article a ORDER BY a.id',
        [],
        '$db->from(Article::class)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => [\'id\' => $a->id, \'label\' => $a->title, 1 => mb_strtoupper($a->title)])->toList()',
    ],
    'values of a relation' => [
        'SELECT a.title, w.name AS writer, r.name AS reviewer FROM Article a JOIN a.author w LEFT JOIN a.reviewer r ORDER BY a.id',
        [],
        '$db->from(Article::class)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => [\'title\' => $a->title, \'writer\' => $a->author->name, \'reviewer\' => $a->reviewer?->name])->toList()',
    ],
    'column' => [
        'SELECT a.title FROM Article a WHERE a.views > 0 ORDER BY a.id',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views > 0)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => $a->title)->toList()',
        'getSingleColumnResult',
    ],
    'single value' => [
        'SELECT a.title FROM Article a WHERE a.id = 1',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->id === 1)->select(fn(Article $a) => $a->title)->first() ?? throw new \\Doctrine\\ORM\\NoResultException()',
        'getSingleScalarResult',
    ],
    'distinct' => [
        'SELECT DISTINCT a.status FROM Article a',
        [],
        '$db->from(Article::class)->select(fn(Article $a) => [\'status\' => $a->status])->distinct()->toList()',
    ],
    'object' => [
        'SELECT NEW Line(a.title, a.views) FROM Article a WHERE a.views > 0 ORDER BY a.id',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views > 0)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => new Line($a->title, $a->views))->toList()',
    ],
    'object with a subquery' => [
        'SELECT NEW Line(a.title, SIZE(a.comments)) FROM Article a ORDER BY a.id',
        [],
        '$db->from(Article::class)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => new Line($a->title, count($a->comments)))->toList()',
    ],
    'expressions' => [
        "SELECT a.id, a.views * 2 + 1 AS x, COALESCE(a.subtitle, a.title) AS y, CASE WHEN a.views > 50 THEN 'high' WHEN a.views > 10 THEN 'medium' ELSE 'low' END AS z, NULLIF(a.views, 0) AS v FROM Article a ORDER BY a.id",
        [],
        '$db->from(Article::class)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => [\'id\' => $a->id, \'x\' => $a->views * 2 + 1, \'y\' => $a->subtitle ?? $a->title, \'z\' => $a->views > 50 ? \'high\' : ($a->views > 10 ? \'medium\' : \'low\'), \'v\' => $a->views === 0 ? null : $a->views])->toList()',
    ],
    'functions' => [
        "SELECT a.id, CONCAT(a.title, ' ', a.status) AS b, SUBSTRING(a.title, 1, 3) AS c, LENGTH(a.title) AS d, ABS(a.views - 50) AS e, MOD(a.views, 7) AS f, TRIM(a.title) AS g FROM Article a ORDER BY a.id",
        [],
        '$db->from(Article::class)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => [\'id\' => $a->id, \'b\' => $a->title . \' \' . $a->status, \'c\' => mb_substr($a->title, 0, 3), \'d\' => mb_strlen($a->title), \'e\' => abs($a->views - 50), \'f\' => $a->views % 7, \'g\' => trim($a->title, \' \')])->toList()',
    ],
    'simple case' => [
        "SELECT a.id, CASE a.status WHEN 'draft' THEN 1 ELSE 0 END AS x FROM Article a ORDER BY a.id",
        [],
        '$db->from(Article::class)->orderBy(fn(Article $a) => $a->id)->select(fn(Article $a) => [\'id\' => $a->id, \'x\' => $a->status === Status::Draft ? 1 : 0])->toList()',
    ],
    'count' => [
        'SELECT COUNT(a.id) FROM Article a WHERE a.views > :min',
        ['min' => ['$min', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views > $min)->count()',
        'getSingleScalarResult',
    ],
    'count of a nullable column' => [
        'SELECT COUNT(a.subtitle) FROM Article a',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->subtitle !== null)->count()',
        'getSingleScalarResult',
    ],
    'count distinct with a collection' => [
        'SELECT COUNT(DISTINCT a.id) FROM Article a JOIN a.comments c WHERE c.rating > 0',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => array_any($a->comments, fn(Comment $c) => $c->rating > 0))->count()',
        'getSingleScalarResult',
    ],
    'count of the rows of a collection' => [
        'SELECT COUNT(a.id) FROM Article a JOIN a.comments c WHERE c.rating > 0 AND a.views > 50',
        [],
        '$db->from(Comment::class)->where(fn(Comment $c) => $c->rating > 0 && $c->article->views > 50)->count()',
        'getSingleScalarResult',
    ],
    'count distinct values' => [
        'SELECT COUNT(DISTINCT a.status) FROM Article a',
        [],
        '$db->from(Article::class)->select(fn(Article $a) => $a->status)->distinct()->count()',
        'getSingleScalarResult',
    ],
    'sum' => [
        'SELECT SUM(a.views) FROM Article a',
        [],
        '$db->from(Article::class)->sum(fn(Article $a) => $a->views)',
        'getSingleScalarResult', ['sum() returns 0 without any row, where SUM returned null'],
    ],
    'average' => [
        'SELECT AVG(c.rating) FROM Comment c',
        [],
        '$db->from(Comment::class)->average(fn(Comment $c) => $c->rating)',
        'getSingleScalarResult',
    ],
    'max through a relation' => [
        'SELECT MAX(w.age) FROM Article a JOIN a.author w',
        [],
        '$db->from(Article::class)->max(fn(Article $a) => $a->author->age)',
        'getSingleScalarResult',
    ],
    'min' => [
        'SELECT MIN(a.views) + 1 FROM Article a',
        [],
        '$db->from(Article::class)->min(fn(Article $a) => $a->views) + 1',
        'getSingleScalarResult',
    ],
    'max of a collection' => [
        'SELECT MAX(c.rating) FROM Article a JOIN a.comments c WHERE a.views < 50',
        [],
        '$db->from(Comment::class)->where(fn(Comment $c) => $c->article->views < 50)->max(fn(Comment $c) => $c->rating)',
        'getSingleScalarResult',
    ],
    'distinct values of a collection' => [
        'SELECT DISTINCT c.body FROM Article a JOIN a.comments c WHERE a.views >= 40',
        [],
        '$db->from(Comment::class)->where(fn(Comment $c) => $c->article->views >= 40)->select(fn(Comment $c) => [\'body\' => $c->body])->distinct()->toList()',
    ],
    'fetch split' => [
        "SELECT a, c FROM Article a LEFT JOIN a.comments c WHERE a.views > 50 OR c.body = 'Old' ORDER BY a.id",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views > 50 || array_any($a->comments, fn(Comment $c) => $c->body === \'Old\'))->include(fn(Article $a) => $a->comments)->orderBy(fn(Article $a) => $a->id)->toList()',
        'getResult', ['the whole collection "comments" is loaded, where the query kept a part of it'],
    ],
    'groups by date' => [
        'SELECT a.publishedAt, COUNT(a.id) AS n FROM Article a GROUP BY a.publishedAt',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => $a->publishedAt, fn(?\\DateTimeImmutable $publishedAt, array $rows) => [\'publishedAt\' => $publishedAt, \'n\' => count($rows)])->toList()',
    ],
    'groups by several values' => [
        'SELECT a.status, a.featured, COUNT(a.id) AS n FROM Article a GROUP BY a.status, a.featured ORDER BY n DESC, a.status, a.featured',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => [\'status\' => $a->status, \'featured\' => $a->featured], fn(array $key, array $rows) => [\'status\' => $key[\'status\'], \'featured\' => $key[\'featured\'], \'n\' => count($rows)])->orderByDescending(fn(array $row) => $row[\'n\'])->orderBy(fn(array $row) => $row[\'status\'])->orderBy(fn(array $row) => $row[\'featured\'])->toList()',
    ],
    'groups by several names' => [
        "SELECT w.name AS writer, r.name AS reviewer, SUM(a.views) AS total FROM Article a JOIN a.author w LEFT JOIN a.reviewer r WHERE w.name <> 'Bob' GROUP BY w.name, r.name HAVING SUM(a.views) > 5 ORDER BY w.name",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->author->name !== \'Bob\')->groupBy(fn(Article $a) => [\'writer\' => $a->author->name, \'reviewer\' => $a->reviewer?->name], fn(array $key, array $rows) => [\'writer\' => $key[\'writer\'], \'reviewer\' => $key[\'reviewer\'], \'total\' => array_sum(array_column($rows, \'views\'))])->where(fn(array $row) => $row[\'total\'] > 5)->orderBy(fn(array $row) => $row[\'writer\'])->toList()',
    ],
    'groups by an identifier' => [
        'SELECT w.id, w.name, SUM(a.views) AS total FROM Writer w JOIN w.articles a GROUP BY w.id, w.name ORDER BY w.id',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => [\'id\' => $a->author->id, \'name\' => $a->author->name], fn(array $key, array $rows) => [\'id\' => $key[\'id\'], \'name\' => $key[\'name\'], \'total\' => array_sum(array_column($rows, \'views\'))])->orderBy(fn(array $row) => $row[\'id\'])->toList()',
    ],
    'groups by an entity' => [
        'SELECT w.name, MAX(a.views) AS best FROM Article a JOIN a.author w GROUP BY w ORDER BY best DESC, w.name',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => [\'id\' => $a->author->id, \'name\' => $a->author->name], fn(array $key, array $rows) => [\'name\' => $key[\'name\'], \'best\' => max(array_column($rows, \'views\'))])->orderByDescending(fn(array $row) => $row[\'best\'])->orderBy(fn(array $row) => $row[\'name\'])->toList()',
    ],
    'groups by several values, as objects' => [
        'SELECT NEW Line(w.name, COUNT(a.id)) FROM Article a JOIN a.author w GROUP BY w.id, w.name',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => [\'id\' => $a->author->id, \'name\' => $a->author->name], fn(array $key, array $rows) => new Line($key[\'name\'], count($rows)))->toList()',
    ],
    'groups' => [
        'SELECT a.status, COUNT(a.id) AS n, SUM(a.views) AS total, MAX(a.views) AS best FROM Article a GROUP BY a.status ORDER BY a.status',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => $a->status, fn(Status $status, array $rows) => [\'status\' => $status, \'n\' => count($rows), \'total\' => array_sum(array_column($rows, \'views\')), \'best\' => max(array_column($rows, \'views\'))])->orderBy(fn(array $row) => $row[\'status\'])->toList()',
    ],
    'groups filtered and sorted' => [
        'SELECT w.name, COUNT(a.id) AS n FROM Article a JOIN a.author w WHERE a.views >= 0 GROUP BY w.name HAVING COUNT(a.id) >= 1 AND COUNT(a.id) < 5 ORDER BY n DESC, w.name ASC',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views >= 0)->groupBy(fn(Article $a) => $a->author->name, fn(string $name, array $rows) => [\'name\' => $name, \'n\' => count($rows)])->where(fn(array $row) => $row[\'n\'] >= 1 && $row[\'n\'] < 5)->orderByDescending(fn(array $row) => $row[\'n\'])->orderBy(fn(array $row) => $row[\'name\'])->toList()',
    ],
    'groups of a relation' => [
        'SELECT IDENTITY(a.author) AS writer, AVG(a.views) AS mean FROM Article a GROUP BY a.author',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => $a->author->id, fn($author, array $rows) => [\'writer\' => $author, \'mean\' => array_sum(array_column($rows, \'views\')) / count($rows)])->toList()',
    ],
    'groups by the rows of a collection' => [
        'SELECT w.name, SUM(a.views) AS total FROM Writer w JOIN w.articles a GROUP BY w.name ORDER BY total DESC, w.name',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => $a->author->name, fn(string $name, array $rows) => [\'name\' => $name, \'total\' => array_sum(array_column($rows, \'views\'))])->orderByDescending(fn(array $row) => $row[\'total\'])->orderBy(fn(array $row) => $row[\'name\'])->toList()',
    ],
    'groups as objects' => [
        'SELECT NEW Line(w.name, COUNT(a.id)) FROM Article a JOIN a.author w GROUP BY w.name HAVING COUNT(a.id) > 1',
        [],
        '$db->from(Article::class)->groupBy(fn(Article $a) => $a->author->name, fn(string $name, array $rows) => new Line($name, count($rows)))->where(fn(Line $row) => $row->value > 1)->toList()',
    ],
    'count by entity' => [
        'SELECT w.id, w.name, COUNT(a.id) AS n FROM Writer w LEFT JOIN w.articles a GROUP BY w.id, w.name ORDER BY n DESC, w.id',
        [],
        '$db->from(Writer::class)->orderByDescending(fn(Writer $w) => count($w->articles))->orderBy(fn(Writer $w) => $w->id)->select(fn(Writer $w) => [\'id\' => $w->id, \'name\' => $w->name, \'n\' => count($w->articles)])->toList()',
    ],
    'count by entity, filtered' => [
        'SELECT w.name, COUNT(a) AS n FROM Writer w JOIN w.articles a GROUP BY w.id, w.name HAVING COUNT(a) > 1',
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => count($w->articles) > 1 && count($w->articles) > 0)->select(fn(Writer $w) => [\'name\' => $w->name, \'n\' => count($w->articles)])->toList()',
    ],
    'entities sorted by a count' => [
        'SELECT a, COUNT(c.id) AS HIDDEN n FROM Article a LEFT JOIN a.comments c GROUP BY a ORDER BY n DESC, a.id ASC',
        [],
        '$db->from(Article::class)->orderByDescending(fn(Article $a) => count($a->comments))->orderBy(fn(Article $a) => $a->id)->toList()',
    ],
    'sorted by an expression' => [
        'SELECT a, SIZE(a.tags) AS HIDDEN n FROM Article a ORDER BY n DESC, a.id',
        [],
        '$db->from(Article::class)->orderByDescending(fn(Article $a) => count($a->tags))->orderBy(fn(Article $a) => $a->id)->toList()',
    ],
    'exists' => [
        'SELECT w FROM Writer w WHERE EXISTS (SELECT 1 FROM Article a WHERE a.author = w AND a.views > :min)',
        ['min' => ['$min', ParameterType::Scalar]],
        '$db->from(Writer::class)->where(fn(Writer $w) => $db->from(Article::class)->any(fn(Article $a) => $a->author->id === $w->id && $a->views > $min))->toList()',
    ],
    'not exists' => [
        'SELECT w FROM Writer w WHERE NOT EXISTS (SELECT c.id FROM Comment c WHERE c.writer = w)',
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => !$db->from(Comment::class)->any(fn(Comment $c) => $c->writer?->id === $w->id))->toList()',
    ],
    'in a subquery' => [
        "SELECT w FROM Writer w WHERE w.id IN (SELECT IDENTITY(c.writer) FROM Comment c WHERE c.body = 'Nice')",
        [],
        '$db->from(Writer::class)->where(fn(Writer $w) => in_array($w->id, $db->from(Comment::class)->where(fn(Comment $c) => $c->body === \'Nice\')->where(fn(Comment $c) => $c->writer?->id !== null)->select(fn(Comment $c) => $c->writer?->id)->toList(), true))->toList()',
    ],
    'not in a subquery' => [
        'SELECT a FROM Article a WHERE a.id NOT IN (SELECT b.id FROM Article b JOIN b.comments c WHERE c.rating > 3)',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => !in_array($a->id, $db->from(Article::class)->where(fn(Article $b) => array_any($b->comments, fn(Comment $c) => $c->rating > 3))->select(fn(Article $b) => $b->id)->toList(), true))->toList()',
    ],
    'in a correlated subquery' => [
        'SELECT a FROM Article a WHERE a.author IN (SELECT w.id FROM Writer w WHERE w.age < a.views)',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $db->from(Writer::class)->any(fn(Writer $w) => $w->age < $a->views && $w->id === $a->author->id))->toList()',
    ],
    'value of a subquery' => [
        'SELECT a FROM Article a WHERE a.views = (SELECT MAX(b.views) FROM Article b)',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->views === $db->from(Article::class)->max(fn(Article $b) => $b->views))->toList()',
    ],
    'selected subquery' => [
        'SELECT w.name, (SELECT COUNT(a.id) FROM Article a WHERE a.author = w) AS n FROM Writer w ORDER BY w.id',
        [],
        '$db->from(Writer::class)->orderBy(fn(Writer $w) => $w->id)->select(fn(Writer $w) => [\'name\' => $w->name, \'n\' => $db->from(Article::class)->where(fn(Article $a) => $a->author->id === $w->id)->count()])->toList()',
    ],
    'hidden variable' => [
        'SELECT a FROM Article a WHERE a.id = :a',
        ['a' => ['$a', ParameterType::Scalar]],
        '$db->from(Article::class)->where(fn(Article $article) => $article->id === $a)->toList()',
    ],
    'current date' => [
        'SELECT a FROM Article a WHERE a.publishedAt < CURRENT_TIMESTAMP()',
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->publishedAt < new \\DateTimeImmutable())->toList()',
        'getResult', ['the current time is the one of PHP, and no longer the one of the database'],
    ],
    'moved date' => [
        "SELECT a FROM Article a WHERE DATE_ADD(a.publishedAt, 1, 'month') > :date",
        ['date' => ['$date']],
        '$db->from(Article::class)->where(fn(Article $a) => $a->publishedAt->modify(\'+1 month\') > $date)->toList()',
    ],
    'update' => [
        "UPDATE Article a SET a.views = a.views + 1, a.subtitle = NULL, a.status = 'draft' WHERE a.id = 2",
        [],
        '$db->from(Article::class)->where(fn(Article $a) => $a->id === 2)->update(fn(Article $a) => [\'views\' => $a->views + 1, \'subtitle\' => null, \'status\' => Status::Draft])',
        'execute',
    ],
    'update a relation' => [
        'UPDATE Article a SET a.reviewer = :writer WHERE a.reviewer IS NULL',
        ['writer' => ['$writer', ParameterType::Entity]],
        '$db->from(Article::class)->where(fn(Article $a) => $a->reviewer === null)->update(fn(Article $a) => [\'reviewer\' => $writer])',
        'execute',
    ],
    'delete' => [
        'DELETE Comment c WHERE c.rating IS NULL',
        [],
        '$db->from(Comment::class)->where(fn(Comment $c) => $c->rating === null)->delete()',
        'execute',
    ],
];
