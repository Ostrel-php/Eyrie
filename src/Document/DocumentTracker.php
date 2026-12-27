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
use Eyrie\Document\Mongo\Writer;
use Eyrie\Exception\LogicException;
use Eyrie\Exception\StaleEntityException;
use Eyrie\Exception\WriteConflictException;
use MongoDB\BSON\Document;

/**
 * Opt-in change tracking of the given documents: save() writes the fields changed since they were tracked.
 *
 * @experimental the document mapper may change in a minor version
 */
final class DocumentTracker
{
    /** @var \WeakMap<object, array<string, string>> fields by document: a forgotten document is not kept alive */
    private \WeakMap $snapshots;

    /**
     * @param \Closure(list<object>, \Closure(): void): void $atomically see DocumentStore
     *
     * @internal created by DocumentStore::track()
     */
    public function __construct(private readonly Writer $writer, private readonly \Closure $atomically)
    {
        $this->snapshots = new \WeakMap();
    }

    /**
     * Takes a snapshot of more documents, such as ones inserted after the tracker was created.
     *
     * @param object ...$documents documents loaded or inserted before
     */
    public function track(object ...$documents): void
    {
        foreach ($documents as $document) {
            $this->snapshots[$document] = self::snapshot($document);
        }
    }

    /** @return array<string, string> each field as MongoDB stores it: two dates or objects are compared by value */
    private static function snapshot(object $document): array
    {
        return array_map(static fn (mixed $value) => (string) Document::fromPHP([$value]), DocumentHydrator::row($document, DocumentMetadata::for($document::class)->fields));
    }

    /**
     * Writes the fields that changed since the snapshot of each document. Several documents are written in a transaction:
     * all the changes are written or none. The snapshots then follow the written values, so that a second save() writes
     * nothing.
     *
     * A list that changed is written as a whole: use DocumentQuery::update() for a list that several requests change.
     *
     * @return int number of updated documents
     *
     * @throws StaleEntityException                when a document with a #[Version] was changed since it was loaded
     * @throws WriteConflictException              when another transaction changes one of the documents at the same time
     * @throws LogicException                      when a list of references was not loaded entirely, and changed
     * @throws \MongoDB\Driver\Exception\Exception when MongoDB refuses the command
     */
    public function save(): int
    {
        $documents = $changes = [];
        foreach ($this->snapshots as $document => $snapshot) {
            $changed = array_keys(array_filter(self::snapshot($document), static fn (string $value, string $field) => ($snapshot[$field] ?? null) !== $value, \ARRAY_FILTER_USE_BOTH));
            if ([] !== $changed) {
                $documents[] = $document;
                $changes[] = $changed;
            }
        }
        $updated = 0;
        ($this->atomically)($documents, function () use ($documents, $changes, &$updated): void {
            foreach ($documents as $i => $document) {
                $updated += $this->writer->update($document, $changes[$i]);
            }
        });
        $this->track(...$documents); // with their new version

        return $updated;
    }
}
