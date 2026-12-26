<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Eyrie\Bridge\Symfony\Attribute\MapEntity;
use Eyrie\Bridge\Symfony\Validator\UniqueEntity;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The attributes of the bridge of Symfony for Doctrine, which Eyrie has too, and the relations of the entities that Symfony
 * gives to the controllers.
 *
 * @internal
 */
final readonly class Attributes
{
    /** The attributes, with the arguments that Eyrie has. */
    private const array NAMES = [
        'Symfony\Bridge\Doctrine\Attribute\MapEntity' => [MapEntity::class, ['id', 'mapping', 'message', 'disabled']],
        'Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity' => [UniqueEntity::class, ['fields', 'message', 'errorPath', 'ignoreNull', 'groups', 'payload']],
    ];
    private const array POSITIONS = [
        MapEntity::class => ['class', 'objectManager', 'expr', 'mapping', 'exclude', 'stripNull', 'id', 'evictCache', 'disabled', 'resolver', 'message'],
        UniqueEntity::class => ['fields', 'message', 'service', 'em', 'entityClass', 'repositoryMethod', 'errorPath', 'ignoreNull'],
    ];

    public function __construct(private Project $project)
    {
    }

    public function apply(Source $source): void
    {
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($source->stmts, Stmt\ClassLike::class) as $class) {
            $this->convert($source, $class->attrGroups, $class);
        }
        foreach ($finder->findInstanceOf($source->stmts, Stmt\ClassMethod::class) as $method) {
            foreach ($method->params as $param) {
                $this->convert($source, $param->attrGroups, $method);
                $this->include($source, $param, $method);
            }
        }
    }

    /** @param array<Node\AttributeGroup> $groups */
    private function convert(Source $source, array $groups, Stmt $stmt): void
    {
        foreach (array_merge(...array_map(static fn (Node\AttributeGroup $group) => $group->attrs, array_values($groups))) as $attribute) {
            [$name, $known] = self::NAMES[Source::name($attribute->name)] ?? [null, []];
            if (null === $name) {
                continue;
            }
            $args = $lost = [];
            foreach ($attribute->args as $i => $arg) {
                $key = $arg->name?->toString() ?? self::POSITIONS[$name][$i] ?? '';
                if ('fields' === $key && \in_array($key, $known, true)) {
                    array_unshift($args, new Arg($arg->value instanceof Node\Scalar\String_ ? self::list([$arg->value]) : $arg->value));
                } elseif (\in_array($key, $known, true)) {
                    $args[] = new Arg($arg->value, name: new Node\Identifier($key));
                } elseif (!\in_array($key, ['class', 'evictCache'], true)) {
                    $lost[] = $key;
                }
            }
            if ([] !== $lost) {
                Source::keep($stmt, null, '#['.$attribute->name->getLast().'] of Eyrie has no argument '.implode(', ', $lost));
                $source->isChanged = true;
                continue;
            }
            [$attribute->name, $attribute->args] = [new Node\Name\FullyQualified($name), $args];
            $source->isChanged = true;
        }
    }

    /** Forgets the repositories that nothing of Doctrine creates any more. */
    public function repositories(Source $source): void
    {
        foreach (new NodeFinder()->findInstanceOf($source->stmts, Stmt\Class_::class) as $class) {
            foreach (array_merge(...array_map(static fn (Node\AttributeGroup $group) => $group->attrs, $class->attrGroups)) as $attribute) {
                if ('Doctrine\ORM\Mapping\Entity' !== Source::name($attribute->name)) {
                    continue;
                }
                $kept = array_values(array_filter($attribute->args, function (Arg $arg): bool {
                    $repository = 'repositoryClass' === ($arg->name?->toString() ?? 'repositoryClass') ? $this->project->classes[strtolower(Access::className($arg->value) ?? '')] ?? null : null;

                    return !$repository instanceof Stmt\Class_ || null !== $repository->extends;
                }));
                if (\count($kept) !== \count($attribute->args)) {
                    $attribute->args = $kept;
                    $source->isChanged = true;
                }
            }
        }
    }

    private function include(Source $source, Param $param, Stmt $method): void
    {
        $paths = isset($this->project->includes->arguments[$param]) ? array_keys(Includes::longest($this->project->includes->arguments[$param])) : [];
        if ([] === $paths) {
            return;
        }
        $include = new Arg(self::list(array_map(static fn (string $path) => new Node\Scalar\String_($path), $paths)), name: new Node\Identifier('include'));
        $source->isChanged = true;
        foreach ($param->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (MapEntity::class === $attribute->name->toString()) {
                    $attribute->args[] = $include;

                    return;
                }
                if ('Symfony\Bridge\Doctrine\Attribute\MapEntity' === Source::name($attribute->name)) {
                    Source::keep($method, null, 'the relations of the entity are read, and #[MapEntity] of Eyrie loads them with include: '.implode(', ', $paths));

                    return;
                }
            }
        }
        $param->attrGroups[] = new Node\AttributeGroup([new Node\Attribute(new Node\Name\FullyQualified(MapEntity::class), [$include])]);
    }

    /** @param list<Expr> $values */
    private static function list(array $values): Expr\Array_
    {
        return new Expr\Array_(array_map(static fn (Expr $value) => new ArrayItem($value), $values), ['kind' => Expr\Array_::KIND_SHORT]);
    }
}
