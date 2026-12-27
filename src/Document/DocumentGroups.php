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

/**
 * The groups of DocumentQuery::groupBy(). As in PHP on the list of results, the closures receive the result of each group:
 * `->where(fn(Sales $s) => $s->total > 100)->orderByDescending(fn(Sales $s) => $s->total)->take(10)`.
 * Immutable: every operator returns a new instance.
 *
 * @template-covariant S
 *
 * @experimental the document mapper may change in a minor version
 */
final class DocumentGroups
{
    private Selection $selection;

    /**
     * @internal use DocumentQuery::groupBy()
     *
     * @param class-string       $class
     * @param \Closure(): Source $groups
     */
    public function __construct(DocumentStore $store, private readonly string $class, \Closure $groups)
    {
        $this->selection = new Selection($store, $class, $groups);
    }

    /** @internal */
    public function __clone()
    {
        $this->selection = clone $this->selection;
    }

    /**
     * Keeps the groups whose result matches: `where(fn(Sales $s) => $s->total > 100)`. The closure receives the result built
     * by groupBy(), and reads its properties or keys.
     *
     * @param \Closure(S): mixed $predicate receives the result of a group, returns a condition
     *
     * @return self<S>
     */
    public function where(\Closure $predicate): self
    {
        $g = clone $this;
        $g->selection->wheres[] = $predicate;

        return $g;
    }

    /**
     * Orders the groups by their result: `orderBy(fn(Sales $s) => $s->total)`. Without it, and for equal results, the groups
     * are ordered by key.
     *
     * @param \Closure(S): mixed $key       receives the result of a group, returns the value to sort by
     * @param \SortDirection     $direction Ascending by default
     *
     * @return self<S>
     */
    public function orderBy(\Closure $key, \SortDirection $direction = \SortDirection::Ascending): self
    {
        $g = clone $this;
        $g->selection->orders[] = [$key, $direction];

        return $g;
    }

    /**
     * Orders the groups by their result, largest first: `orderByDescending(fn(Sales $s) => $s->total)->take(10)` keeps the
     * ten best.
     *
     * @param \Closure(S): mixed $key receives the result of a group, returns the value to sort by
     *
     * @return self<S>
     */
    public function orderByDescending(\Closure $key): self
    {
        return $this->orderBy($key, \SortDirection::Descending);
    }

    /**
     * Keeps the first groups only.
     *
     * @param int $count the number of groups
     *
     * @return self<S>
     */
    public function take(int $count): self
    {
        $g = clone $this;
        $g->selection->limit = $count;

        return $g;
    }

    /**
     * Leaves out the first groups.
     *
     * @param int $count the number of groups to leave out
     *
     * @return self<S>
     */
    public function skip(int $count): self
    {
        $g = clone $this;
        $g->selection->offset = $count;

        return $g;
    }

    /** Number of groups, after where(), take() and skip(). */
    public function count(): int
    {
        return $this->selection->count();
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
     * Runs the query and returns the result of every group.
     *
     * @return list<S>
     */
    public function toList(): array
    {
        /** @var list<S> $results */
        $results = $this->selection->results();

        return $results;
    }

    /**
     * Runs the query and returns the result of the first group, or null when there is none.
     *
     * @return S|null
     */
    public function first(): mixed
    {
        return $this->take(1)->toList()[0] ?? null;
    }
}
