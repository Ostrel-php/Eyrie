<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Mapping;

use Eyrie\Closure\Warmer;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Finds the entities or the documents of an application.
 *
 * @internal
 */
final class ClassFinder
{
    /**
     * @param class-string     $attribute the one that the classes have
     * @param iterable<string> $paths     files or directories
     *
     * @return list<class-string> sorted by name
     */
    public static function find(string $attribute, iterable $paths): array
    {
        $name = new \ReflectionClass($attribute)->getShortName();
        $classes = [];
        foreach ($paths as $path) {
            foreach (Warmer::files($path) as $file) {
                $code = (string) file_get_contents($file);
                if (!str_contains($code, $name)) {
                    continue;
                }
                $ast = new NodeTraverser(new NameResolver())->traverse(new ParserFactory()->createForHostVersion()->parse($code) ?? []);
                foreach (new NodeFinder()->findInstanceOf($ast, Node\Stmt\Class_::class) as $node) {
                    $class = (string) $node->namespacedName;
                    if (class_exists($class) && [] !== new \ReflectionClass($class)->getAttributes($attribute)) {
                        $classes[] = $class;
                    }
                }
            }
        }
        sort($classes);

        return $classes;
    }
}
