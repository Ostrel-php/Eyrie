<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Exception\LogicException;
use Eyrie\Exception\RuntimeException;
use Eyrie\Exception\WriteConflictException;
use Eyrie\QueryLogger;
use MongoDB\BSON\Document;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\CursorInterface;
use MongoDB\Driver\Exception\RuntimeException as ServerError;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Server;
use MongoDB\Driver\Session;
use MongoDB\Driver\WriteResult;

/**
 * The commands sent to a database of MongoDB, and its running transaction.
 *
 * @phpstan-type Update array{q: array<mixed>, u: array<mixed>, multi?: bool, upsert?: bool}
 *
 * @internal
 */
final class Connection
{
    /** Version of the protocol of MongoDB 8.0. */
    private const int OLDEST = 25;
    private const array TYPES = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private ?bool $isReplicaSet = null;
    private ?Session $session = null;
    /** What cancelled the running transaction: MongoDB has no savepoint. */
    private ?\Throwable $failure = null;

    public function __construct(public readonly Manager $manager, public readonly string $database, private readonly ?QueryLogger $logger = null)
    {
    }

    /**
     * Runs an aggregation: every query is one.
     *
     * @param list<array<string, mixed>> $pipeline
     */
    public function aggregate(string $collection, array $pipeline, ?int $batch = null): CursorInterface
    {
        return $this->command(['aggregate' => $collection, 'pipeline' => $pipeline, 'cursor' => null === $batch ? new \stdClass() : ['batchSize' => $batch]]);
    }

    /** @param array<string, mixed> $command */
    public function command(array $command): CursorInterface
    {
        $cursor = $this->send($command, fn (array $options) => $this->manager->executeCommand($this->database, new Command($command), $options));
        $cursor->setTypeMap(self::TYPES);

        return $cursor;
    }

    /** @param list<array<string, mixed>> $documents */
    public function insert(string $collection, array $documents): void
    {
        $bulk = new BulkWrite();
        foreach ($documents as $document) {
            $bulk->insert($document);
        }
        $this->write($collection, $bulk, ['insert' => $collection, 'documents' => $documents]);
    }

    /** @param list<Update> $updates */
    public function update(string $collection, array $updates): WriteResult
    {
        $bulk = new BulkWrite();
        foreach ($updates as $update) {
            $bulk->update($update['q'], $update['u'], ['multi' => $update['multi'] ?? false, 'upsert' => $update['upsert'] ?? false]);
        }

        return $this->write($collection, $bulk, ['update' => $collection, 'updates' => $updates]);
    }

    /**
     * @param array<mixed> $filter
     *
     * @return int number of deleted documents
     */
    public function delete(string $collection, array $filter, bool $one): int
    {
        $bulk = new BulkWrite();
        $bulk->delete($filter, ['limit' => $one]);

        return $this->write($collection, $bulk, ['delete' => $collection, 'deletes' => [['q' => (object) $filter, 'limit' => (int) $one]]])->getDeletedCount();
    }

    /** @param array<string, mixed> $command what the driver sends, for the logger */
    private function write(string $collection, BulkWrite $bulk, array $command): WriteResult
    {
        return $this->send($command, fn (array $options) => $this->manager->executeBulkWrite("{$this->database}.$collection", $bulk, $options));
    }

    /**
     * Runs the closure in a transaction. A nested call joins the one that runs: when it fails, everything is cancelled.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function transaction(\Closure $work): mixed
    {
        if (null !== $this->session) {
            try {
                return $work();
            } catch (\Throwable $e) {
                $this->failure ??= $e;
                throw $e;
            }
        }
        $this->check();
        if (true !== $this->isReplicaSet) {
            throw new LogicException('A transaction of MongoDB needs a replica set, even of one server: start it with `mongod --replSet rs0`, then run rs.initiate() once. The insert() of several documents is a transaction');
        }
        $session = $this->manager->startSession();
        $session->startTransaction();
        $this->session = $session;
        try {
            $result = $work();
            $this->checkTransaction();
            $this->failing(static fn () => $session->commitTransaction());

            return $result;
        } catch (\Throwable $e) {
            try {
                $session->isInTransaction() && $session->abortTransaction();
            } catch (ServerError) {
                // lost connection: the server cancels the transaction, and $e tells why
            }
            throw $e;
        } finally {
            $this->session = $this->failure = null;
        }
    }

    private function checkTransaction(): void
    {
        if (null !== $this->failure) {
            throw $this->failure instanceof WriteConflictException ? new WriteConflictException($this->failure) : new RuntimeException('The transaction is cancelled: one of its commands or nested transactions failed, and MongoDB has no savepoint to go back to', 0, $this->failure);
        }
    }

    /**
     * @template T
     *
     * @param array<string, mixed>              $command
     * @param \Closure(array<string, mixed>): T $send    receives the options that give the transaction
     *
     * @return T
     */
    private function send(array $command, \Closure $send): mixed
    {
        $this->check();
        $this->checkTransaction();
        $start = hrtime(true);
        $result = $this->failing(fn () => $send(null === $this->session ? [] : ['session' => $this->session]));
        $this->logger?->log(Document::fromPHP($command)->toRelaxedExtendedJSON(), [], (hrtime(true) - $start) / 1e6);

        return $result;
    }

    /**
     * Notes an error of the server, which cancels the running transaction.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function failing(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (ServerError $e) {
            if (null === $this->session) {
                throw $e;
            }
            throw $this->failure = $e->hasErrorLabel('TransientTransactionError') ? new WriteConflictException($e) : $e;
        }
    }

    /** What the server is: known from the connection, without a round trip. */
    private function check(): void
    {
        if (null !== $this->isReplicaSet) {
            return;
        }
        $server = $this->manager->selectServer();
        if (self::OLDEST > ($server->getInfo()['maxWireVersion'] ?? 0)) {
            throw new LogicException('The document mapper needs MongoDB 8.0 or later');
        }
        $this->isReplicaSet = Server::TYPE_STANDALONE !== $server->getType();
    }
}
