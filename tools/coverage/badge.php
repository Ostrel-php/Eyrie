<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

/*
 * Reads the line coverage of a Clover report, writes the JSON of a shields.io badge, and fails under a minimum.
 * php tools/coverage/badge.php <clover.xml> <coverage.json> [minimum percent]
 */

[, $clover, $badge] = $argv + [null, null, null];
$minimum = isset($argv[3]) && '' !== $argv[3] ? (float) $argv[3] : null;
if (!is_string($clover) || !is_string($badge)) {
    fwrite(STDERR, "Usage: php tools/coverage/badge.php <clover.xml> <coverage.json> [minimum percent]\n");
    exit(2);
}

$metrics = simplexml_load_file($clover)?->project->metrics ?? null;
$statements = (int) ($metrics['statements'] ?? 0);
if (0 === $statements) {
    fwrite(STDERR, "$clover has no measured line\n");
    exit(1);
}
$percent = floor((int) $metrics['coveredstatements'] / $statements * 1000) / 10;

file_put_contents($badge, json_encode([
    'schemaVersion' => 1,
    'label' => 'coverage',
    'message' => sprintf('%.1f%%', $percent),
    'color' => match (true) {
        $percent >= 90 => 'brightgreen',
        $percent >= 80 => 'green',
        $percent >= 70 => 'yellow',
        default => 'orange',
    },
], JSON_THROW_ON_ERROR)."\n");

printf("Line coverage: %.1f%% of %d lines\n", $percent, $statements);
if (null !== $minimum && $percent < $minimum) {
    fwrite(STDERR, sprintf("The line coverage is under the minimum of %.1f%%\n", $minimum));
    exit(1);
}
