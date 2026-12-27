<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Closure\Warmer;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Document\Mongo\Connection;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Document\Mongo\MongoLanguage;
use Eyrie\Document\Mongo\MongoRenderer;
use Eyrie\Document\Mongo\Writer;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Exception\WriteConflictException;
use Eyrie\Filter;
use Eyrie\Hydrator;
use Eyrie\QueryLogger;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;

/**
 * Entry point of the document mapper, for MongoDB 8.0 or later. Holds no state tied to an HTTP request: can be created once
 * per worker.
 *
 * @phpstan-import-type Compiled from MongoLanguage
 *
 * @experimental the document mapper may change in a minor version
 */
final class DocumentStore
{
    /** @internal */
    public readonly Connection $connection;
    /**
     * @internal its statistics may be read, as the profiler does
     *
     * @var LambdaCompiler<Compiled>
     */
    public readonly LambdaCompiler $compiler;
    private Writer $writer;
    /** @var list<Filter> */
    private array $filters = [];
    /** @var array{value: mixed, document: ?object}|null the tenant of forTenant(), or a null value for allTenants() */
    private ?array $tenant = null;

    /**
     * Reads and writes the documents of a database:
     * `new DocumentStore(new Manager('mongodb://mongo:27017/?replicaSet=rs0'), 'shop', __DIR__.'/var/eyrie')`.
     *
     * @param Manager          $manager    the connection of the extension: `$client->getManager()` with the library `mongodb/mongodb`
     * @param string           $database   the name of the database
     * @param string           $cacheDir   the directory of the translated closures, which can be the one of a Database
     * @param bool             $autoReload whether a closure whose file changed is translated again: true in development, false in
     *                                     production, where the files only change with a deployment
     * @param QueryLogger|null $logger     receives every command as JSON, with its duration
     */
    public function __construct(Manager $manager, string $database, string $cacheDir, bool $autoReload = true, ?QueryLogger $logger = null)
    {
        $this->connection = new Connection($manager, $database, $logger);
        $this->writer = new Writer($this->connection, $this->tenant(...));
        /** @var LambdaCompiler<Compiled> $compiler PHPStan forgets the literals of the shape */
        $compiler = new LambdaCompiler(new MongoLanguage(), $cacheDir, $autoReload);
        $this->compiler = $compiler;
    }

    /**
     * Starts a query on the documents of a class: `$store->from(Order::class)->where(fn(Order $o) => $o->total > 500)->toList()`.
     * Nothing is sent before a method that runs the query, such as toList().
     *
     * @template T of object
     *
     * @param class-string<T> $class a class with #[Document]
     *
     * @return DocumentQuery<T, T>
     */
    public function from(string $class): DocumentQuery
    {
        /** @var DocumentQuery<T, T> $query without select(), the results are the documents */
        $query = new DocumentQuery($this, $class);

        return $query;
    }

    /**
     * Starts a query on the documents that the stages of an aggregation return, for what has no closure, such as a search
     * index or `$graphLookup`: `$store->fromPipeline(Order::class, [['$search' => [...]]])->where(...)->toList()`.
     * Every operator applies, and so do the tenant, the soft delete and the filters, on the documents that the stages return.
     * The dates and the enums of PHP are converted. Never write a value received from a request as a key of a stage: MongoDB
     * would run it as an operator.
     *
     * @template T of object
     *
     * @param class-string<T>            $class    the class whose fields the stages return
     * @param list<array<string, mixed>> $pipeline the stages, as MongoDB documents them
     *
     * @return DocumentQuery<T, T>
     */
    public function fromPipeline(string $class, array $pipeline): DocumentQuery
    {
        array_walk_recursive($pipeline, static function (mixed &$value): void {
            $value = $value instanceof \DateTimeInterface || $value instanceof \BackedEnum ? DocumentHydrator::value($value) : $value;
        });
        /** @var DocumentQuery<T, T> $query without select(), the results are the documents */
        $query = new DocumentQuery($this, $class, $pipeline);

        return $query;
    }

    /**
     * A copy whose queries also match the conditions of the filters, such as the region of the request:
     * `$store->filtered(new RegionFilter($region))`. The copy shares the connection and its transaction; this store is
     * unchanged. The conditions are also added to the queries of include(): a nullable reference to a hidden document is
     * null, and it is left out of a list. They apply to the set-based update() and delete(), not to the writes of given
     * documents.
     *
     * @param Filter ...$filters each gives the condition of the documents it names
     */
    public function filtered(Filter ...$filters): self
    {
        return $this->copy([...$this->filters, ...array_values($filters)], $this->tenant);
    }

    /**
     * A copy without the filters of the given classes: `$store->unfiltered(RegionFilter::class)`, for an administration page.
     *
     * @param class-string<Filter> ...$classes the classes of the filters to remove
     */
    public function unfiltered(string ...$classes): self
    {
        return $this->copy(array_values(array_filter($this->filters, static fn (Filter $filter) => !array_any($classes, static fn (string $class) => $filter instanceof $class))), $this->tenant);
    }

    /** @internal a copy without any filter: a unique index does not know them */
    public function withoutFilters(): self
    {
        return $this->copy([], $this->tenant);
    }

    /**
     * A copy whose queries and writes of the documents with a #[Tenant] only see the ones of this tenant. The copy shares the
     * connection and its transaction; this store is unchanged. Without forTenant() or allTenants(), a query or a write of
     * such a document throws.
     *
     * @param int|string|object $tenant a document, such as the customer of the request, or the value of the property with the
     *                                  #[Tenant]: an id, an ObjectId or a BackedEnum
     */
    public function forTenant(int|string|object $tenant): self
    {
        return $this->copy($this->filters, ['value' => DocumentHydrator::value($tenant), 'document' => \is_object($tenant) && DocumentMetadata::isDocument($tenant::class) ? $tenant : null]);
    }

    /** A copy that reads and writes the documents of every tenant, for administration and commands. */
    public function allTenants(): self
    {
        return $this->copy($this->filters, ['value' => null, 'document' => null]);
    }

    /**
     * The tenant of the documents of a class with a #[Tenant]: a null value for all of them.
     *
     * @return array{value: mixed, document: ?object}
     */
    private function tenant(string $class): array
    {
        return $this->tenant ?? throw new LogicException("$class has a #[Tenant]: choose it with forTenant(), or read every tenant with allTenants()");
    }

    /**
     * @param list<Filter>                                $filters
     * @param array{value: mixed, document: ?object}|null $tenant
     */
    private function copy(array $filters, ?array $tenant): self
    {
        $store = clone $this;
        [$store->filters, $store->tenant] = [$filters, $tenant];
        $store->writer = new Writer($store->connection, $store->tenant(...));

        return $store;
    }

    /**
     * What every query adds to its conditions: the tenant, the filters, and the documents that are not deleted.
     *
     * @internal
     *
     * @param class-string $class
     * @param bool|null    $deleted true for the deleted documents only, null for all of them
     *
     * @return list<array<mixed>>
     */
    public function conditions(string $class, ?bool $deleted): array
    {
        $meta = DocumentMetadata::for($class);
        $conditions = [];
        $tenant = null === $meta->tenant ? null : $this->tenant($class)['value'];
        if (null !== $meta->tenant && null !== $tenant) {
            $field = $meta->fields[$meta->tenant];
            if ($field->type->isObjectId() && !$tenant instanceof ObjectId) {
                throw new InvalidArgumentException("The tenant of $class is an ObjectId, ".get_debug_type($tenant).' given');
            }
            $conditions[] = [$field->stored => ['$eq' => $tenant]];
        }
        foreach ($this->filters as $filter) {
            $closure = $filter->condition($class);
            if (null !== $closure) {
                [$compiled, $values] = $this->compiler->compile($closure, 'filter', $class);
                $conditions[] = MongoRenderer::condition($compiled['condition'] ?? null, $values);
            }
        }
        if (null !== $meta->softDelete && null !== $deleted) {
            $conditions[] = [$meta->fields[$meta->softDelete]->stored => [$deleted ? '$ne' : '$eq' => null]];
        }

        return array_values(array_filter($conditions));
    }

    /**
     * A document of which only the key is known, without a query: to write or compare a reference, such as
     * `new Order($store->reference(Customer::class, $id))`. Reading another property throws a LogicException.
     *
     * @template T of object
     *
     * @param class-string<T>   $class the class of the document
     * @param int|string|object $id    its key
     *
     * @return T
     *
     * @throws MappingException when the value is not the one of a key of this class
     */
    public function reference(string $class, int|string|object $id): object
    {
        return DocumentHydrator::reference($class, $id);
    }

    /**
     * Inserts the documents, and gives an ObjectId to the ones whose key has this type and no value. A document that refers
     * to another one can be given with it, in any order.
     * Several documents are inserted in a transaction, all of them or none: it needs a replica set.
     *
     * @param object ...$documents the documents to insert, of one or several classes
     *
     * @throws InvalidArgumentException                     when a property has no value, or one of another type
     * @throws \MongoDB\Driver\Exception\BulkWriteException when MongoDB refuses a document, such as a duplicate key
     */
    public function insert(object ...$documents): void
    {
        $this->atomically(array_values($documents), fn () => $this->writer->insert($documents), restore: false);
    }

    /**
     * Inserts the documents, or updates the one that has the same key: `upsert(fn(Product $p) => $p->sku, ...$products)`.
     * The key is the one of the document or a #[Unique] of its class, whose index must exist: MongoDB would otherwise insert
     * two documents when two requests do it at the same time. Every initialized property is written, except the key. Each
     * document gets the key of the one that is stored. Several documents are written in a transaction.
     * A document with a #[SoftDelete] that was deleted is restored. The key contains the #[Tenant], if there is one.
     *
     * @template T of object
     *
     * @param \Closure(T): mixed $key          the property of the key, or an array of them for several properties
     * @param T                  ...$documents documents of a single class
     *
     * @throws LogicException                      when the key is not a unique key of the class, or when the class has a #[Version]
     * @throws InvalidArgumentException            when the documents are not of the same class, or two of them have the same key
     * @throws \MongoDB\Driver\Exception\Exception when MongoDB refuses the command
     */
    public function upsert(\Closure $key, object ...$documents): void
    {
        $this->upsertAll($key, array_values($documents), true);
    }

    /**
     * Inserts the documents whose key is not stored, and leaves the ones that have it unchanged:
     * `insertMissing(fn(Product $p) => $p->sku, ...$products)`. Each document gets the key of the one that is stored, inserted
     * or not. The rules of upsert() apply.
     *
     * @template T of object
     *
     * @param \Closure(T): mixed $key          the property of the key, or an array of them for several properties
     * @param T                  ...$documents documents of a single class
     *
     * @throws LogicException                      as upsert()
     * @throws InvalidArgumentException            as upsert()
     * @throws \MongoDB\Driver\Exception\Exception as upsert()
     */
    public function insertMissing(\Closure $key, object ...$documents): void
    {
        $this->upsertAll($key, array_values($documents), false);
    }

    /** @param list<object> $documents */
    private function upsertAll(\Closure $key, array $documents, bool $update): void
    {
        if ([] === $documents) {
            return;
        }
        $paths = $this->compiler->compile($key, 'include', $documents[0]::class)[0]['paths'] ?? [];
        $this->atomically($documents, fn () => $this->writer->upsert($documents, $paths, $update), restore: false);
    }

    /**
     * Writes every initialized property of the documents, by key: a null removes its field, and the fields that the class
     * does not have are kept. Several documents are updated in a transaction. A document that no longer exists is not an
     * error, unless it has a #[Version]: use track() to write only the fields that changed.
     *
     * An embedded object is written as a whole, without the fields that its class does not have.
     *
     * @param object ...$documents the documents to update
     *
     * @throws StaleEntityException                when a document with a #[Version] was changed since it was loaded
     * @throws WriteConflictException              when another transaction changes one of the documents at the same time
     * @throws LogicException                      when a list of references was not loaded entirely, and changed
     * @throws \MongoDB\Driver\Exception\Exception when MongoDB refuses the command
     */
    public function update(object ...$documents): void
    {
        $this->atomically(array_values($documents), function () use ($documents): void {
            array_walk($documents, fn (object $document) => $this->writer->update($document));
        });
    }

    /**
     * Deletes the documents by key. Several documents are deleted in a transaction. The references to them are kept: MongoDB
     * has no foreign keys.
     *
     * @param object ...$documents the documents to delete
     *
     * @throws StaleEntityException                when a document with a #[Version] was changed since it was loaded
     * @throws WriteConflictException              when another transaction changes one of the documents at the same time
     * @throws \MongoDB\Driver\Exception\Exception when MongoDB refuses the command
     */
    public function delete(object ...$documents): void
    {
        $this->atomically(array_values($documents), function () use ($documents): void {
            array_walk($documents, fn (object $document) => $this->writer->delete($document));
        });
    }

    /**
     * Marks documents with a #[SoftDelete] as deleted now, by key, and sets their property: the queries leave them out from
     * then on. Several documents are written in a transaction.
     *
     * @param object ...$documents the documents to mark as deleted
     *
     * @throws LogicException         when a document has no #[SoftDelete]
     * @throws StaleEntityException   when a document with a #[Version] was changed since it was loaded
     * @throws WriteConflictException when another transaction changes one of the documents at the same time
     */
    public function softDelete(object ...$documents): void
    {
        $this->writeDeletion(array_values($documents), new \DateTimeImmutable());
    }

    /**
     * Restores documents marked as deleted by softDelete(): their date of deletion becomes null. Several documents are
     * written in a transaction.
     *
     * @param object ...$documents the documents to restore
     *
     * @throws LogicException         when a document has no #[SoftDelete]
     * @throws StaleEntityException   when a document with a #[Version] was changed since it was loaded
     * @throws WriteConflictException when another transaction changes one of the documents at the same time
     */
    public function restore(object ...$documents): void
    {
        $this->writeDeletion(array_values($documents), null);
    }

    /** @param list<object> $documents */
    private function writeDeletion(array $documents, ?\DateTimeImmutable $at): void
    {
        $this->atomically($documents, function () use ($documents, $at): void {
            foreach ($documents as $document) {
                $meta = DocumentMetadata::for($document::class);
                $property = $meta->softDelete ?? throw new LogicException("{$meta->class} has no #[SoftDelete]: delete() deletes it");
                $previous = Hydrator::values($document)[$property] ?? null;
                Hydrator::assign($document, $property, $at);
                try {
                    $this->writer->update($document, [$meta->fields[$property]->stored]);
                } catch (\Throwable $e) {
                    Hydrator::assign($document, $property, $previous);
                    throw $e;
                }
            }
        });
    }

    /**
     * Follows the changes of documents, to write only the fields that changed:
     * `$tracker = $store->track($order); $order->note = 'Fragile'; $tracker->save();`.
     *
     * @param object ...$documents documents loaded or inserted before
     */
    public function track(object ...$documents): DocumentTracker
    {
        $tracker = new DocumentTracker($this->writer, $this->atomically(...));
        $tracker->track(...$documents);

        return $tracker;
    }

    /**
     * Translates the closures on the documents of the given files or directories into the cache, so that no request
     * translates them. Run it on deployment, after clearing the cache directory: the Symfony and Laravel commands do it.
     *
     * @param iterable<string> $paths the files or directories of the code that holds queries
     *
     * @return array{compiled: int, errors: list<string>} the number of closures translated, and the errors of those that cannot
     *                                                    be: fail the deployment when there are some
     */
    public function warm(iterable $paths): array
    {
        return new Warmer(null, $this->compiler)->warm($paths);
    }

    /**
     * Runs the closure in a transaction: committed when it returns, cancelled when it throws, and the exception is thrown
     * again. Every query of this store belongs to it. It needs a replica set, even of one server: a LogicException tells it.
     *
     * MongoDB has no savepoint: when a nested call fails, or a command in it, the whole transaction is cancelled and the next
     * commands are refused. Two transactions that change the same document do not wait for each other: the second one throws a
     * WriteConflictException, and can be run again.
     *
     * @template T
     *
     * @param \Closure(self): T $work receives this store
     *
     * @return T the return value of the closure
     */
    public function transaction(\Closure $work): mixed
    {
        return $this->connection->transaction(fn () => $work($this));
    }

    /**
     * Runs the writes of several documents in a transaction, so that all of them are written or none. When it fails, the
     * properties that the writes changed, such as a version, are put back.
     *
     * @param list<object>     $documents
     * @param \Closure(): void $work
     */
    private function atomically(array $documents, \Closure $work, bool $restore = true): void
    {
        if (2 > \count($documents)) {
            $work();

            return;
        }
        $snapshot = $restore ? Hydrator::snapshot($documents, DocumentMetadata::written(...)) : [];
        try {
            $this->connection->transaction($work);
        } catch (\Throwable $e) {
            $restore && Hydrator::restore($documents, $snapshot);
            throw $e;
        }
    }
}
