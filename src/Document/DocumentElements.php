<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document;

use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mongo\Selection;
use Eyrie\Document\Mongo\Source;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;

/**
 * Immutable query on the elements of a list, one result for each: see DocumentQuery::elements(). Every closure receives the
 * element, and can take its document as a second parameter: `->where(fn(Line $l, Order $o) => $l->sku === $sku && $o->paid)`.
 *
 * The elements are values: they are changed with DocumentQuery::update(), or with their document.
 *
 * @template E the element, received by every closure
 * @template D of object its document, the second parameter of every closure
 * @template R = E the type of the results, changed by select()
 *
 * @implements \IteratorAggregate<int, R>
 *
 * @experimental the document mapper may change in a minor version
 */
final class DocumentElements implements \IteratorAggregate
{
    private Selection $selection;

    /**
     * Created by DocumentQuery::elements().
     *
     * @param class-string<D>    $class
     * @param \Closure(): Source $elements
     *
     * @internal
     */
    public function __construct(private readonly DocumentStore $store, private readonly string $class, \Closure $elements)
    {
        $this->selection = new Selection($store, $class, $elements);
    }

    /** @internal */
    public function __clone()
    {
        $this->selection = clone $this->selection;
    }

    /**
     * Keeps the elements for which the closure is true: `where(fn(Line $l) => $l->sku === $sku && $l->quantity > 5)`. An
     * index of the list finds the documents that have such an element. Several calls are combined with AND: one call finds
     * the documents that have a single element with all its conditions.
     *
     * @param \Closure(E, D): mixed $predicate receives the element and its document, returns a condition
     *
     * @return self<E, D, R>
     */
    public function where(\Closure $predicate): self
    {
        $q = clone $this;
        $q->selection->wheres[] = $predicate;

        return $q;
    }

    /**
     * Sorts the elements by a value: `orderBy(fn(Line $l) => $l->sku)`. Without it, they come in the order of their
     * documents, then of the list. The elements without value come first in ascending order, as in DocumentQuery::orderBy().
     *
     * @param \Closure(E, D): mixed $key       receives the element and its document, returns the value to sort by
     * @param \SortDirection        $direction Ascending by default; orderByDescending() is a shortcut for Descending
     *
     * @return self<E, D, R>
     */
    public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $q = clone $this;
        $q->selection->orders[] = [$key, $direction];

        return $q;
    }

    /**
     * Sorts the elements by a value, largest first: the same as `orderBy($key, \SortDirection::Descending)`.
     *
     * @param \Closure(E, D): mixed $key receives the element and its document, returns the value to sort by
     *
     * @return self<E, D, R>
     */
    public function orderByDescending(\Closure $key): self
    {
        return $this->orderBy($key, \SortDirection::Descending);
    }

    /**
     * Keeps the first elements only.
     *
     * @param int $count the number of elements
     *
     * @return self<E, D, R>
     */
    public function take(int $count): self
    {
        $q = clone $this;
        $q->selection->limit = $count;

        return $q;
    }

    /**
     * Leaves out the first elements.
     *
     * @param int $count the number of elements to leave out
     *
     * @return self<E, D, R>
     */
    public function skip(int $count): self
    {
        $q = clone $this;
        $q->selection->offset = $count;

        return $q;
    }

    /**
     * Returns something else than the elements, such as
     * `select(fn(Line $l, Order $o) => ['order' => $o->number, 'sku' => $l->sku])`.
     *
     * @template S
     *
     * @param \Closure(E, D): S $projection receives the element and its document, returns the result
     *
     * @return self<E, D, S>
     */
    public function select(\Closure $projection): self
    {
        $q = clone $this;
        $q->selection->projection = $projection;

        return $q;
    }

    /**
     * Keeps a single one of the equal results: `elements(fn(Article $a) => $a->tags)->distinct()`.
     *
     * @return self<E, D, R>
     */
    public function distinct(): self
    {
        $q = clone $this;
        $q->selection->isDistinct = true;

        return $q;
    }

    /**
     * Groups the elements by a key, as DocumentQuery::groupBy() does with the documents:
     * `groupBy(fn(Line $l) => $l->sku, fn(string $sku, array $lines) => ['sku' => $sku, 'sold' => array_sum(array_column($lines, 'quantity'))])`.
     *
     * @template K
     * @template S
     *
     * @param \Closure(E, D): K                 $key    receives the element and its document, returns the key of its group
     * @param \Closure(K, non-empty-list<E>): S $result receives the key and the elements of a group
     *
     * @return DocumentGroups<S>
     *
     * @throws LogicException when the query runs, if orderBy(), take(), skip() or distinct() come before it
     */
    public function groupBy(\Closure $key, \Closure $result): DocumentGroups
    {
        /** @var DocumentGroups<S> $groups */
        $groups = new DocumentGroups($this->store, $this->class, fn () => $this->selection->groups($key, $result));

        return $groups;
    }

    /** Number of elements, after distinct(), take() and skip(). */
    public function count(): int
    {
        return $this->selection->count();
    }

    /**
     * Whether an element matches: `any()`, or `any(fn(Line $l) => $l->quantity > 100)` as a shortcut of where().
     *
     * @param (\Closure(E, D): mixed)|null $predicate an extra condition
     */
    public function any(?\Closure $predicate = null): bool
    {
        return (null === $predicate ? $this : $this->where($predicate))->selection->any();
    }

    /**
     * Sum of a value over the elements: 0 when there is none, as array_sum([]).
     *
     * @param \Closure(E, D): (int|float|null) $selector receives the element and its document, returns the value to add up
     *
     * @throws LogicException when the closure returns something else than a single number
     */
    public function sum(\Closure $selector): int|float
    {
        $sum = $this->selection->aggregate('$sum', $selector);

        return \is_int($sum) || \is_float($sum) ? $sum : 0;
    }

    /**
     * Average of a value over the elements, null when there is none.
     *
     * @param \Closure(E, D): (int|float|null) $selector receives the element and its document, returns the value
     *
     * @throws LogicException when the closure returns something else than a single number
     */
    public function average(\Closure $selector): ?float
    {
        $average = $this->selection->aggregate('$avg', $selector);

        return \is_int($average) || \is_float($average) ? (float) $average : null;
    }

    /**
     * Smallest value over the elements, null when there is none. Works on numbers, texts and dates.
     *
     * @template V
     *
     * @param \Closure(E, D): V $selector receives the element and its document, returns the value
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
     * Largest value over the elements, null when there is none. Works on numbers, texts and dates.
     *
     * @template V
     *
     * @param \Closure(E, D): V $selector receives the element and its document, returns the value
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
        return ['aggregate' => DocumentMetadata::for($this->class)->collection, 'pipeline' => $this->selection->query()[0]];
    }

    /**
     * Reads the results by batches: `foreach ($query as $line)`.
     *
     * @return \Generator<int, R>
     *
     * @throws MappingException when an element has not the fields of its class
     */
    public function getIterator(): \Generator
    {
        /** @var \Generator<int, R> $results */
        $results = $this->selection->iterate();

        return $results;
    }

    /**
     * Runs the query and returns all its results.
     *
     * @return list<R>
     *
     * @throws MappingException when an element has not the fields of its class
     */
    public function toList(): array
    {
        /** @var list<R> $results */
        $results = $this->selection->results();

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
}
