<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Document\Mongo;

use Eyrie\Exception\LogicException;
use Eyrie\QueryLogger;
use MongoDB\BSON\Document;
use MongoDB\Driver\Command;
use MongoDB\Driver\CursorInterface;
use MongoDB\Driver\Manager;

/**
 * The commands sent to a database of MongoDB.
 *
 * @internal
 */
final class Connection
{
    /** Version of the protocol of MongoDB 8.0. */
    private const int OLDEST = 25;
    private const array TYPES = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private bool $isChecked = false;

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
        $this->check();
        $start = hrtime(true);
        $cursor = $this->manager->executeCommand($this->database, new Command($command));
        $this->log($command, $start);
        $cursor->setTypeMap(self::TYPES);

        return $cursor;
    }

    /** The version of the server is known from the connection. */
    private function check(): void
    {
        if ($this->isChecked) {
            return;
        }
        $version = $this->manager->selectServer()->getInfo()['maxWireVersion'] ?? 0;
        if (self::OLDEST > $version) {
            throw new LogicException('The document mapper needs MongoDB 8.0 or later');
        }
        $this->isChecked = true;
    }

    /** @param array<string, mixed> $command */
    private function log(array $command, int $start): void
    {
        $this->logger?->log(Document::fromPHP($command)->toRelaxedExtendedJSON(), [], (hrtime(true) - $start) / 1e6);
    }
}
