<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document;

use Eyrie\Closure\LambdaCompiler;
use Eyrie\Document\Mongo\Connection;
use Eyrie\Document\Mongo\DocumentHydrator;
use Eyrie\Document\Mongo\MongoLanguage;
use Eyrie\Exception\MappingException;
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
}
