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
use Eyrie\Document\Mongo\Connection;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Document\Mongo\MongoLanguage;
use Eyrie\Document\Mongo\Writer;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\MappingException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Exception\WriteConflictException;
use Eyrie\Hydrator;
use Eyrie\QueryLogger;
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
        $this->writer = new Writer($this->connection);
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
