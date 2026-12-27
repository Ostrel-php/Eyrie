<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document;

use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Document\Mongo\Selection;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression\Member;
use Eyrie\Expression\PathCondition;

/**
 * Immutable query on the documents of a class, with the operators of Query: every one returns a new instance. A `foreach`
 * on it reads the results by batches, for the ones that do not fit in memory.
 *
 * In the signatures, `D` is the class of the document, received by every closure, and `R` the type of the results: the
 * document, or what select() returns.
 *
 * @template D of object the document, received by every closure
 * @template R = D the type of the results, changed by select()
 *
 * @implements \IteratorAggregate<int, R>
 *
 * @experimental the document mapper may change in a minor version
 */
final class DocumentQuery implements \IteratorAggregate
{
    /** Number of documents that a `foreach` reads at once. */
    private const int BATCH = 1000;

    private Selection $selection;

    /**
     * Created by DocumentStore::from().
     *
     * @param class-string<D> $class
     *
     * @internal
     */
    public function __construct(private readonly DocumentStore $store, private readonly string $class)
    {
        $this->selection = new Selection($store, $class);
    }

    public function __clone()
    {
        $this->selection = clone $this->selection;
    }

    /**
     * The class of the documents that the query reads.
     *
     * @return class-string<D>
     */
    public function document(): string
    {
        return $this->class;
    }

    /**
     * Keeps the documents for which the closure is true:
     * `where(fn(Order $o) => $o->shipping->country === 'FR' && array_any($o->lines, fn(Line $l) => $l->sku === $sku))`.
     * The closure is translated to the query language of MongoDB, with the meaning that it has in PHP. Several calls are
     * combined with AND. The variables of the closure are always compared as values, and never read as operators.
     *
     * @param \Closure(D): mixed $predicate receives the document, returns a condition
     *
     * @return self<D, R>
     */
    public function where(\Closure $predicate): self
    {
        $q = clone $this;
        $q->selection->wheres[] = $predicate;

        return $q;
    }

    /**
     * Filters on a property known at run time, such as a filter sent by a client: `wherePath('shipping.country', '=', 'FR')`.
     * The path is checked against the mapping.
     *
     * @param string                                                             $path       property names separated by dots
     * @param '='|'<>'|'<'|'<='|'>'|'>='|'in'|'startsWith'|'endsWith'|'contains' $operator   the comparison
     * @param mixed                                                              $value      the value compared, a list for `in`
     * @param bool                                                               $ignoreCase for startsWith, endsWith and contains:
     *                                                                                       compares in lower case
     *
     * @return self<D, R>
     *
     * @throws InvalidArgumentException when the operator is unknown
     */
    public function wherePath(string $path, string $operator, mixed $value, bool $ignoreCase = false): self
    {
        $q = clone $this;
        $q->selection->wheres[] = PathCondition::of($path, $operator, $value, $ignoreCase);

        return $q;
    }

    /**
     * Sorts the results by a value: `orderBy(fn(Order $o) => $o->createdAt)`. Several calls sort by the first key, then by
     * the next ones. The documents without value come first in ascending order, as MongoDB sorts them: an index then gives
     * the order. This differs from the ORM, where they come last.
     *
     * @param \Closure(D): mixed $key       receives the document, returns the value to sort by
     * @param \SortDirection     $direction Ascending by default; orderByDescending() is a shortcut for Descending
     *
     * @return self<D, R>
     */
    public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->selection->orders[] = [$key, $direction];

        return $q;
    }

    /**
     * Sorts the results by a value, largest first: the same as `orderBy($key, \SortDirection::Descending)`.
     *
     * @param \Closure(D): mixed $key receives the document, returns the value to sort by
     *
     * @return self<D, R>
     */
    public function orderByDescending(\Closure $key): self
    {
        return $this->orderBy($key, \SortDirection::Descending);
    }

    /**
     * Sorts by a property known at run time, such as a sort field sent by a client: `orderByPath('shipping.city')`. The path
     * is checked against the mapping.
     *
     * @param string         $path      property names separated by dots
     * @param \SortDirection $direction Ascending by default
     *
     * @return self<D, R>
     *
     * @throws UntranslatableExpression when the query runs, if the path is not a property of the document
     */
    public function orderByPath(string $path, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->selection->orders[] = [new Member(0, explode('.', $path)), $direction];

        return $q;
    }

    /**
     * Keeps the first results only. Use it after orderBy(): without an order, MongoDB returns the documents in any order.
     *
     * @param int $count the number of results
     *
     * @return self<D, R>
     */
    public function take(int $count): self
    {
        $q = clone $this;
        $q->selection->limit = $count;

        return $q;
    }

    /**
     * Leaves out the first results. The server still reads the documents that it skips.
     *
     * @param int $count the number of results to leave out
     *
     * @return self<D, R>
     */
    public function skip(int $count): self
    {
        $q = clone $this;
        $q->selection->offset = $count;

        return $q;
    }

    /** Number of matching documents, after take() and skip(). */
    public function count(): int
    {
        return $this->selection->count();
    }

    /**
     * Whether a document matches: `any()`, or `any(fn(Order $o) => $o->total > 500)` as a shortcut of where().
     *
     * @param (\Closure(D): mixed)|null $predicate an extra condition
     */
    public function any(?\Closure $predicate = null): bool
    {
        return (null === $predicate ? $this : $this->where($predicate))->selection->any();
    }

    /**
     * Sum of a value over the matching documents: 0 when there is none, as array_sum([]).
     *
     * @param \Closure(D): (int|float|null) $selector receives the document, returns the value to add up
     *
     * @throws LogicException when the closure returns something else than a single number
     */
    public function sum(\Closure $selector): int|float
    {
        $sum = $this->selection->aggregate('$sum', $selector);

        return \is_int($sum) || \is_float($sum) ? $sum : 0;
    }

    /**
     * Average of a value over the matching documents, null when there is none.
     *
     * @param \Closure(D): (int|float|null) $selector receives the document, returns the value
     *
     * @throws LogicException when the closure returns something else than a single number
     */
    public function average(\Closure $selector): ?float
    {
        $average = $this->selection->aggregate('$avg', $selector);

        return \is_int($average) || \is_float($average) ? (float) $average : null;
    }

    /**
     * Smallest value over the matching documents, null when there is none. Works on numbers, texts and dates.
     *
     * @template V
     *
     * @param \Closure(D): V $selector receives the document, returns the value
     *
     * @return V|null
     *
     * @throws LogicException when the closure returns something else than a single value
     */
    public function min(\Closure $selector): mixed
    {
        /** @var V|null $min read with the type of the property */
        $min = $this->selection->aggregate('$min', $selector);

        return $min;
    }

    /**
     * Largest value over the matching documents, null when there is none. Works on numbers, texts and dates.
     *
     * @template V
     *
     * @param \Closure(D): V $selector receives the document, returns the value
     *
     * @return V|null
     *
     * @throws LogicException when the closure returns something else than a single value
     */
    public function max(\Closure $selector): mixed
    {
        /** @var V|null $max read with the type of the property */
        $max = $this->selection->aggregate('$max', $selector);

        return $max;
    }

    /**
     * The command sent to MongoDB, without running it: to read in a test or a log.
     *
     * @return array{aggregate: string, pipeline: list<array<string, mixed>>} the collection, and the stages of the aggregation
     */
    public function toCommand(): array
    {
        return ['aggregate' => DocumentMetadata::for($this->class)->collection, 'pipeline' => $this->selection->stages()];
    }

    /**
     * Reads the results by batches: `foreach ($query as $order)`.
     *
     * @return \Generator<int, R>
     *
     * @throws MappingException when a document has not the fields of its class
     */
    public function getIterator(): \Generator
    {
        $i = 0;
        foreach ($this->selection->run($this->selection->stages(), self::BATCH) as $document) {
            /** @var array<string, mixed> $document see Connection::TYPES */
            /** @var list<R> $results */
            $results = [DocumentHydrator::document($this->class, $document)];
            yield $i++ => $results[0];
        }
    }

    /**
     * Runs the query and returns all its results.
     *
     * @return list<R>
     *
     * @throws MappingException when a document has not the fields of its class
     */
    public function toList(): array
    {
        /** @var list<R> $results */
        $results = array_map(fn (array $document) => DocumentHydrator::document($this->class, $document), $this->selection->rows($this->selection->stages()));

        return $results;
    }

    /**
     * Runs the query and returns the first result, or null when there is none. Use orderBy() to choose which one.
     *
     * @return R|null
     */
    public function first(): mixed
    {
        return $this->take(1)->toList()[0] ?? null;
    }

    /**
     * Deletes the matching documents in one command, without loading them:
     * `$store->from(Session::class)->where(fn(Session $s) => $s->expiresAt < $now)->delete()`.
     *
     * @return int number of deleted documents
     *
     * @throws LogicException after take() or skip()
     */
    public function delete(): int
    {
        return $this->selection->delete();
    }

    /**
     * Updates the matching documents in one command, without loading them: `update(fn(User $u) => ['age' => $u->age + 1])`.
     * Each document is changed atomically, lists included: two requests that add an element at the same time both succeed.
     *
     * - add elements: `['tags' => [...$a->tags, $tag]]`
     * - remove some: `['tags' => array_values(array_filter($a->tags, fn(string $t) => $t !== $old))]`
     *
     * @param \Closure(D): array<string, mixed> $values new values by property, computed from the document
     *
     * @return int number of matching documents
     *
     * @throws LogicException after take() or skip()
     */
    public function update(\Closure $values): int
    {
        return $this->selection->update($values);
    }
}
