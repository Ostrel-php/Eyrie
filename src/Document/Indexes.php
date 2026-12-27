<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document;

use Eyrie\Document\Mapping\Document;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Exception\MappingException;
use Eyrie\Mapping\ClassFinder;
use MongoDB\Driver\Exception\CommandException;

/**
 * The indexes that the documents declare with #[Index] and #[Unique], compared with the ones of the database. An index is
 * never removed nor replaced.
 *
 * @phpstan-type Definition array{name: string, key: array<string, mixed>, unique: bool, partialFilterExpression?: array<mixed>}
 *
 * @experimental the document mapper may change in a minor version
 */
final class Indexes
{
    /** Code of the error of a collection that does not exist yet. */
    private const int NO_COLLECTION = 26;

    /**
     * The indexes of the documents found in the given paths: `new Indexes($store, [__DIR__.'/src'])`. The `eyrie.php` of
     * vendor/bin/eyrie returns it.
     *
     * @param DocumentStore    $store the database to compare or to change
     * @param iterable<string> $paths the files or directories that hold the documents
     */
    public function __construct(private readonly DocumentStore $store, private readonly iterable $paths)
    {
    }

    /**
     * Compares the indexes.
     *
     * @return array{missing: list<string>, different: list<string>, undeclared: list<string>} what to do for each index: to
     *                                                                                         create, to replace by hand, and the ones that no document declares, such as a text
     *                                                                                         index
     */
    public function check(): array
    {
        $result = ['missing' => [], 'different' => [], 'undeclared' => []];
        foreach ($this->compare() as $collection => ['missing' => $missing, 'different' => $different, 'undeclared' => $undeclared]) {
            foreach ($missing as $index) {
                $result['missing'][] = $collection.': '.self::describe($index);
            }
            foreach ($different as $name => $index) {
                $result['different'][] = \sprintf('%s: %s must be %s. Run db.getCollection(%s).dropIndex(%s), then create it again', $collection, $name, self::describe($index), json_encode($collection), json_encode($name));
            }
            foreach ($undeclared as $name) {
                $result['undeclared'][] = "$collection: $name";
            }
        }

        return $result;
    }

    /**
     * Creates the missing indexes. MongoDB keeps the collection available for reads and writes meanwhile.
     *
     * @return list<string> the indexes that were created
     *
     * @throws \MongoDB\Driver\Exception\Exception when the server refuses one, such as a unique index on repeated values
     */
    public function create(): array
    {
        $created = [];
        foreach ($this->compare() as $collection => ['missing' => $missing]) {
            if ([] !== $missing) {
                $this->store->connection->command(['createIndexes' => $collection, 'indexes' => $missing]);
                array_push($created, ...array_map(static fn (array $index) => $collection.': '.self::describe($index), $missing));
            }
        }

        return $created;
    }

    /** @return array<string, array{missing: list<Definition>, different: array<string, Definition>, undeclared: list<string>}> by collection */
    private function compare(): array
    {
        $result = [];
        foreach ($this->declared() as $collection => $declared) {
            $existing = $this->existing($collection);
            $missing = $different = [];
            foreach ($declared as $key => $index) {
                $sameKey = array_filter($existing, static fn (array $stored) => $stored['key'] === $key);
                $found = array_find_key($sameKey, static fn (array $stored) => $stored['unique'] === $index['unique'] && $stored['options'] == ($index['partialFilterExpression'] ?? null)) ?? array_key_first($sameKey);
                if (null === $found) {
                    $missing[] = $index;
                    continue;
                }
                if ($existing[$found]['unique'] !== $index['unique'] || $existing[$found]['options'] != ($index['partialFilterExpression'] ?? null)) {
                    $different[$found] = $index;
                }
                unset($existing[$found]);
            }
            $result[$collection] = ['missing' => $missing, 'different' => $different, 'undeclared' => array_keys($existing)];
        }

        return $result;
    }

    /** @return array<string, array<string, Definition>> by collection, then by key */
    private function declared(): array
    {
        $collections = $classes = [];
        foreach (ClassFinder::find(Document::class, $this->paths) as $class) {
            $meta = DocumentMetadata::for($class);
            if (isset($classes[$meta->collection])) {
                throw new MappingException("Two documents are stored in the collection {$meta->collection}: {$classes[$meta->collection]} and $class");
            }
            $classes[$meta->collection] = $class;
            $indexes = [];
            foreach ($meta->indexes as ['fields' => $fields, 'optional' => $optional, 'unique' => $isUnique]) {
                $index = ['name' => implode('_', array_map(static fn (string $field) => $field.'_1', $fields)), 'key' => array_fill_keys($fields, 1), 'unique' => $isUnique];
                if ($isUnique && [] !== $optional) {
                    // several documents can have no value: MongoDB would refuse the second one
                    $index['partialFilterExpression'] = array_fill_keys($optional, ['$exists' => true]);
                }
                $key = self::key($index['key']);
                $indexes[$key] = $isUnique || !isset($indexes[$key]) ? $index : $indexes[$key];
            }
            $collections[$meta->collection] = $indexes;
        }

        return $collections;
    }

    /** @return array<string, array{key: string, unique: bool, options: mixed}> the indexes of a collection by name, without the one of _id */
    private function existing(string $collection): array
    {
        try {
            $cursor = $this->store->connection->command(['listIndexes' => $collection]);
        } catch (CommandException $e) {
            return self::NO_COLLECTION === $e->getCode() ? [] : throw $e;
        }
        $indexes = [];
        /** @var array{name: string, key: array<string, mixed>, unique?: bool, partialFilterExpression?: array<mixed>} $index */
        foreach ($cursor as $index) {
            if ('_id_' !== $index['name']) {
                // any other option makes it another index: the declared ones have none
                $options = array_diff_key($index, array_flip(['v', 'name', 'key', 'unique', 'ns', 'background', 'partialFilterExpression']));
                $indexes[$index['name']] = ['key' => self::key($index['key']), 'unique' => $index['unique'] ?? false, 'options' => [] === $options ? $index['partialFilterExpression'] ?? null : $options];
            }
        }

        return $indexes;
    }

    /** @param array<string, mixed> $key */
    private static function key(array $key): string
    {
        // MongoDB reads an index in both directions
        $sign = \in_array(current($key), [-1, -1.0], true) ? -1 : 1;

        return (string) json_encode(array_map(static fn (mixed $value) => is_numeric($value) ? (int) $value * $sign : $value, $key));
    }

    /** @param Definition $index */
    private static function describe(array $index): string
    {
        $partial = isset($index['partialFilterExpression']) ? ', only where '.implode(' and ', array_keys($index['partialFilterExpression'])).' exists' : '';

        return ($index['unique'] ? 'a unique index on ' : 'an index on ').implode(', ', array_keys($index['key'])).$partial;
    }
}
