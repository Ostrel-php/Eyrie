<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie;

use Eyrie\Bridge\Entities;
use Eyrie\Document\DocumentQuery;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Mapping\Metadata;

/**
 * The finders of the repositories of Doctrine, for a repository that no longer extends one of its classes. The class
 * declares its entity in the constant `ENTITY`, and has a `Eyrie\Database` in its property `$db`, or the class of a document
 * and a `Eyrie\Document\DocumentStore`:
 *
 *     final class ArticleRepository
 *     {
 *         // @use FindsEntities<Article>, in a docblock, for the static analysis
 *         use FindsEntities;
 *
 *         private const string ENTITY = Article::class;
 *
 *         public function __construct(private readonly Database $db)
 *         {
 *         }
 *     }
 *
 * The relations are not loaded when the code reads them: `$include` gives the ones to load, as in Query::include(). Each of
 * its elements is a closure, or the list of the closures of a path that goes through a collection.
 *
 * @template T of object
 */
trait FindsEntities
{
    /**
     * The entity that has a primary key, null when there is none.
     *
     * @param mixed                                   $id      the primary key, by property for a composite one
     * @param list<\Closure|non-empty-list<\Closure>> $include the relations to load
     *
     * @return T|null
     */
    public function find(mixed $id, array $include = []): ?object
    {
        /** @var array<string, mixed> $criteria */
        $criteria = \is_array($id) ? $id : [DocumentMetadata::isDocument(self::ENTITY) ? DocumentMetadata::for(self::ENTITY)->key->property : Metadata::for(self::ENTITY)->keys[0] => $id];

        return $this->findOneBy($criteria, include: $include);
    }

    /**
     * All the entities.
     *
     * @param list<\Closure|non-empty-list<\Closure>> $include the relations to load
     *
     * @return list<T>
     */
    public function findAll(array $include = []): array
    {
        return $this->findBy([], include: $include);
    }

    /**
     * The entities that have these values.
     *
     * @param array<string, mixed>                      $criteria values by property: a list for one of them, null for none
     * @param array<string, string|\SortDirection>|null $orderBy  "ASC" or "DESC" by property
     * @param int|null                                  $limit    the number of entities, null for all of them
     * @param int|null                                  $offset   the number of entities to skip
     * @param list<\Closure|non-empty-list<\Closure>>   $include  the relations to load
     *
     * @return list<T>
     */
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null, array $include = []): array
    {
        $query = $this->matching($criteria);
        foreach ($include as $path) {
            $query = $query->include(...\is_array($path) ? $path : [$path]);
        }
        foreach ($orderBy ?? [] as $property => $direction) {
            $query = $query->orderByPath($property, match (true) {
                $direction instanceof \SortDirection => $direction,
                'DESC' === strtoupper($direction) => \SortDirection::Descending,
                default => \SortDirection::Ascending,
            });
        }
        $query = null === $offset ? $query : $query->skip($offset);

        return (null === $limit ? $query : $query->take($limit))->toList();
    }

    /**
     * The first entity that has these values, null when there is none.
     *
     * @param array<string, mixed>                      $criteria values by property: a list for one of them, null for none
     * @param array<string, string|\SortDirection>|null $orderBy  "ASC" or "DESC" by property
     * @param list<\Closure|non-empty-list<\Closure>>   $include  the relations to load
     *
     * @return T|null
     */
    public function findOneBy(array $criteria, ?array $orderBy = null, array $include = []): ?object
    {
        return $this->findBy($criteria, $orderBy, 1, include: $include)[0] ?? null;
    }

    /**
     * The number of entities that have these values.
     *
     * @param array<string, mixed> $criteria values by property: a list for one of them, null for none
     */
    public function count(array $criteria = []): int
    {
        return $this->matching($criteria)->count();
    }

    /**
     * @param array<string, mixed> $criteria
     *
     * @return Query<T, T>|DocumentQuery<T, T>
     */
    private function matching(array $criteria): Query|DocumentQuery
    {
        /** @var Query<T, T>|DocumentQuery<T, T> $query */
        $query = $this->db->from(self::ENTITY);
        foreach ($criteria as $property => $value) {
            // a text given by a request, for a property of another type
            $read = static fn (mixed $value) => \is_string($value) && null !== Entities::field(self::ENTITY, $property) ? Entities::value(self::ENTITY, $property, $value) ?? throw new Exception\InvalidArgumentException(\sprintf('"%s" is not a value of %s::$%s', $value, self::ENTITY, $property)) : $value;
            $query = \is_array($value) ? $query->wherePath($property, 'in', array_map($read, $value)) : $query->wherePath($property, '=', $read($value));
        }

        return $query;
    }
}
