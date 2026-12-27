<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Document\Mongo\Includer;
use Eyrie\Document\Mongo\Inclusion;
use Eyrie\Document\Mongo\Selection;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\InvalidCursorException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\UntranslatableExpression;
use Eyrie\Expression\Member;
use Eyrie\Expression\PathCondition;
use Eyrie\Page;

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
    private Selection $selection;
    /** @var list<non-empty-list<\Closure|string>> the calls of include(), each one with its next steps */
    private array $includes = [];
    /** @var list<\Closure> their closures, in the order of the source */
    private array $navigations = [];

    /**
     * Created by DocumentStore::from().
     *
     * @param class-string<D>            $class
     * @param list<array<string, mixed>> $pipeline see DocumentStore::fromPipeline()
     *
     * @internal
     */
    public function __construct(private readonly DocumentStore $store, private readonly string $class, array $pipeline = [])
    {
        $this->selection = new Selection($store, $class, pipeline: $pipeline);
    }

    /** @internal */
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
     * Returns something else than the documents: a value, an array or an object built from their fields, such as
     * `select(fn(Order $o) => ['number' => $o->number, 'city' => $o->shipping->city])` or
     * `select(fn(Order $o) => new OrderSummary($o->number, count($o->lines)))`. The server only sends the fields used, and
     * include() is ignored.
     *
     * @template S
     *
     * @param \Closure(D): S $projection receives the document, returns the result
     *
     * @return self<D, S>
     */
    public function select(\Closure $projection): self
    {
        $q = clone $this;
        $q->selection->projection = $projection;

        return $q;
    }

    /**
     * Keeps a single one of the equal results: `select(fn(Order $o) => $o->shipping->country)->distinct()`.
     *
     * @return self<D, R>
     */
    public function distinct(): self
    {
        $q = clone $this;
        $q->selection->isDistinct = true;

        return $q;
    }

    /**
     * Groups the documents by a key, and turns each group into a result with the native PHP functions:
     * `count($rows)`, `array_sum(array_column($rows, 'total'))`, `min()` and `max()` of `array_map(fn(...) => ..., $rows)`.
     * `groupBy(fn(Order $o) => $o->shipping->city, fn(string $city, array $orders) => ['city' => $city, 'total' => array_sum(array_column($orders, 'total'))])`.
     * An array groups by several values: `groupBy(fn(Order $o) => [$o->status, $o->paid], fn(array $key, array $orders) => ...)`,
     * where `$key[0]` is the status. The documents without a value are one group, whose key is null.
     * What follows applies to the groups: see DocumentGroups.
     *
     * @template K
     * @template S
     *
     * @param \Closure(D): K                    $key    receives the document, returns the key of its group: a value, or an array of values
     * @param \Closure(K, non-empty-list<D>): S $result receives the key and the rows of a group, which always has rows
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

    /**
     * Starts a query on the elements of a list, one result for each: `elements(fn(Order $o) => $o->lines)`. The closures
     * that follow receive an element, and can take its document as a second parameter:
     * `->where(fn(Line $l, Order $o) => $l->sku === $sku && $o->paid)`. A condition on the elements uses an index of the
     * list, as array_any() does.
     *
     * @template E
     *
     * @param \Closure(D): iterable<E> $list receives the document, returns the list: a property with #[ListOf], or a part of it with array_filter()
     *
     * @return DocumentElements<E, D>
     */
    public function elements(\Closure $list): DocumentElements
    {
        /** @var DocumentElements<E, D> $elements */
        $elements = new DocumentElements($this->store, $this->class, fn () => $this->selection->elements($list));

        return $elements;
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

    /**
     * Reads the documents of a class with a #[SoftDelete] that were deleted too.
     *
     * @return self<D, R>
     */
    public function withDeleted(): self
    {
        return $this->deleted(null);
    }

    /**
     * Reads only the documents of a class with a #[SoftDelete] that were deleted.
     *
     * @return self<D, R>
     */
    public function onlyDeleted(): self
    {
        return $this->deleted(true);
    }

    /** @return self<D, R> */
    private function deleted(?bool $deleted): self
    {
        if (null === DocumentMetadata::for($this->class)->softDelete) {
            throw new LogicException("{$this->class} has no #[SoftDelete]: its documents cannot be deleted softly");
        }
        $q = clone $this;
        $q->selection->deleted = $deleted;

        return $q;
    }

    /**
     * Loads references with the documents: `include(fn(Order $o) => $o->customer)`, or several paths with
     * `include(fn(Order $o) => [$o->customer->country, $o->warehouse])`. Each reference of a path is loaded with a second
     * query, whatever the number of documents. The collections of #[ReferencedBy] and the lists of references are loaded in
     * the same way:
     * - the next closures start from the documents of a collection: `include(fn(Customer $c) => $c->orders, fn(Order $o) => $o->warehouse)`
     * - array_filter() loads a part of it: `include(fn(Customer $c) => array_filter($c->orders, fn(Order $o) => $o->total > 100))`.
     *
     * A reference that is not included stays uninitialized: reading it throws an Error of PHP. A reference to a document that
     * no longer exists is null, or throws a LogicException when its property cannot be null; it is left out of a list. Ignored
     * with select().
     *
     * @param \Closure(D): mixed $navigation receives the document, returns a reference, a path of references, or an array of them
     * @param \Closure           ...$then    the next steps, from the documents of the collection reached before
     *
     * @return self<D, R>
     */
    public function include(\Closure $navigation, \Closure ...$then): self
    {
        $q = clone $this;
        $q->includes[] = [$navigation, ...array_values($then)];
        array_push($q->navigations, $navigation, ...array_values($then));

        return $q;
    }

    /**
     * include() of a reference, or of a path such as `lines.product`, whose name is known at run time.
     *
     * @internal
     *
     * @return self<D, R>
     */
    public function includePath(string $path): self
    {
        $q = clone $this;
        $q->includes[] = explode('.', $path);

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
        return ['aggregate' => DocumentMetadata::for($this->class)->collection, 'pipeline' => $this->selection->query()[0]];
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
        /** @var \Generator<int, R> $results */
        $results = $this->selection->iterate($this->documents(...));

        return $results;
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
        $results = $this->selection->results($this->documents(...));

        return $results;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<D>
     */
    private function documents(array $rows): array
    {
        $documents = array_map(fn (array $row) => DocumentHydrator::document($this->class, $row), $rows);
        if ([] !== $this->includes) {
            $includer = new Includer($this->store);
            $tree = new Inclusion();
            foreach ($this->includes as $steps) {
                $includer->add($tree, $this->class, $steps, $this->navigations);
            }
            $includer->load($this->class, $documents, $rows, $tree);
        }

        return $documents;
    }

    /**
     * The compiler of its store: a query that reads another database is sent as a list.
     *
     * @internal
     *
     * @return LambdaCompiler<covariant array<string, mixed>>
     */
    public function compiler(): LambdaCompiler
    {
        return $this->store->compiler;
    }

    /**
     * The keys of the documents as they are stored, for `in_array($o->customer, $query->toList())`: null with select().
     *
     * @internal
     *
     * @return list<mixed>|null
     */
    public function keys(): ?array
    {
        return $this->selection->keysOfDocuments();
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
     * One page of the results, by cursor: it starts after the last document of the previous page, which MongoDB finds in an
     * index, however far it is: `#[Index('createdAt', 'id')]` for an order by date, in both directions. The key ends the
     * order, so that pages do not overlap on equal values. The cursor holds the sorted values of a document, readable by the
     * client.
     *
     * @param int         $size   number of documents, at least one
     * @param string|null $cursor next or previous of another page of this query, null for the first page
     *
     * @return Page<R>
     *
     * @throws InvalidCursorException when the cursor is invalid, or was built for another order
     */
    public function page(int $size, ?string $cursor = null): Page
    {
        /** @var Page<R> $page */
        $page = $this->selection->page($size, $cursor, $this->documents(...));

        return $page;
    }

    /**
     * Marks the matching documents of a class with a #[SoftDelete] as deleted now, in one command.
     *
     * @return int number of deleted documents
     *
     * @throws LogicException after take(), skip() or fromPipeline()
     */
    public function softDelete(): int
    {
        return $this->selection->softDelete();
    }

    /**
     * Deletes the matching documents in one command, without loading them:
     * `$store->from(Session::class)->where(fn(Session $s) => $s->expiresAt < $now)->delete()`.
     *
     * On a class with a #[SoftDelete], the documents already deleted are left out: use withDeleted() to purge them.
     *
     * @return int number of deleted documents
     *
     * @throws LogicException after take(), skip() or fromPipeline()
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
     * @throws LogicException after take(), skip() or fromPipeline()
     */
    public function update(\Closure $values): int
    {
        return $this->selection->update($values);
    }
}
