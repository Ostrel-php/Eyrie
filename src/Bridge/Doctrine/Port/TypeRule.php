<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;

/**
 * Writes the types of TypeCollector to a file.
 *
 * @internal
 *
 * @implements Rule<CollectedDataNode>
 */
final readonly class TypeRule implements Rule
{
    public function __construct(private string $file)
    {
    }

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        file_put_contents($this->file, json_encode($node->get(TypeCollector::class), \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE));

        return [];
    }
}
