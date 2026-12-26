<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\QueryBuilder;
use Eyrie\Bridge\Doctrine\Context;
use Eyrie\Bridge\Doctrine\NotConvertible;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;

/**
 * Reads the calls that find entities without a query, such as `$em->find()` and `$repository->findBy()`, as if they were
 * written with a query builder.
 *
 * @internal
 */
final readonly class Finders
{
    /** The method of a query by the finder that it does the work of. */
    public const array METHODS = ['find' => 'getOneOrNullResult', 'findall' => 'getResult', 'findby' => 'getResult', 'findoneby' => 'getOneOrNullResult', 'count' => 'getSingleScalarResult'];

    /** The names of their arguments, in order. */
    private const array ARGUMENTS = ['find' => ['id', 'lockMode', 'lockVersion'], 'findall' => [], 'findby' => ['criteria', 'orderBy', 'limit', 'offset'], 'findoneby' => ['criteria', 'orderBy'], 'count' => ['criteria']];

    public function __construct(private Project $project, private Texts $texts)
    {
    }

    /**
     * The entity and the finder that a call uses, null when it is something else.
     *
     * @return array{class-string|null, string, list<Expr>}|null the entity, null when it is not found, then the finder and its arguments
     */
    public function read(Expr\MethodCall $call): ?array
    {
        $method = $call->name instanceof Identifier ? $call->name->toString() : '';
        $name = strtolower($method);
        $isManager = 'find' === $name && $this->project->access->isManager($call->var);
        $args = [];
        foreach ($call->args as $i => $arg) {
            $position = $arg instanceof Arg && null !== $arg->name ? array_search($arg->name->toString(), $isManager ? ['className', ...self::ARGUMENTS['find']] : self::ARGUMENTS[$name] ?? [], true) : $i;
            if (!$arg instanceof Arg || $arg->unpack || !\is_int($position)) {
                return null;
            }
            $args[$position] = $arg->value;
        }
        for ($i = max([-1, ...array_keys($args)]); 0 <= $i; --$i) {
            $args[$i] ??= new Expr\ConstFetch(new Name('null'));
        }
        ksort($args);
        $args = array_values($args);
        if ($isManager) {
            return [isset($args[0]) ? Access::className($args[0]) : null, $name, \array_slice($args, 1)];
        }
        if (!$this->project->access->isRepository($call->var)) {
            return null;
        }
        if (isset(self::METHODS[$name])) {
            return [$this->project->access->repositoryEntity($call->var), $name, $args];
        }
        if (1 === preg_match('/^(findBy|findOneBy|countBy)([A-Z]\w*)$/', $method, $m) && null === $this->project->access->method($call) && isset($args[0])) {
            $criteria = new Expr\Array_([new \PhpParser\Node\ArrayItem($args[0], new Scalar\String_(lcfirst($m[2])))], ['kind' => Expr\Array_::KIND_SHORT]);

            return [$this->project->access->repositoryEntity($call->var), 'countBy' === $m[1] ? 'count' : strtolower($m[1]), [$criteria, ...\array_slice($args, 1)]];
        }

        return null;
    }

    /**
     * @param class-string $entity
     * @param list<Expr>   $args
     *
     * @throws NotConvertible
     */
    public function builder(string $entity, string $finder, array $args, Expr $database, Track $track): Builder
    {
        $metadata = $this->project->doctrine->getClassMetadata($entity);
        $alias = strtolower($metadata->getReflectionClass()->getShortName()[0]);
        $query = new QueryBuilder($this->project->doctrine)->select('count' === $finder ? "COUNT($alias)" : $alias)->from($entity, $alias);
        $builder = new Builder($query, $track, $database);
        $builder->isCriteria = true;
        if ('findall' === $finder) {
            return $builder;
        }
        if ('find' === $finder) {
            $builder->lock = isset($args[1]) ? self::lock($this->texts->value($args[1], [])) : null;
            $keys = $metadata->getIdentifierFieldNames();
            $id = $args[0] ?? throw new NotConvertible('find() without an identifier');
            $criteria = 1 === \count($keys) && !$id instanceof Expr\Array_ ? [$keys[0] => $id] : $this->pairs($id);
        } else {
            $criteria = isset($args[0]) ? $this->pairs($args[0]) : [];
        }
        foreach ($criteria as $property => $value) {
            if (!$metadata->hasField($property) && !($metadata->hasAssociation($property) && !$metadata->isAssociationInverseSide($property))) {
                throw new NotConvertible("$finder() on \"$property\", which is not a column of the entity");
            }
            $this->condition($builder, "$alias.$property", $value);
        }
        if ('findby' === $finder || 'findoneby' === $finder) {
            foreach (isset($args[1]) ? $this->pairs($args[1]) : [] as $property => $direction) {
                $query->addOrderBy("$alias.$property", $this->texts->text($direction, []));
            }
        }
        if ('findby' === $finder) {
            $builder->limit = self::limit($args[2] ?? null);
            $builder->offset = self::limit($args[3] ?? null);
        }

        return $builder;
    }

    public static function lock(mixed $mode): ?string
    {
        return match ($mode) {
            LockMode::PESSIMISTIC_WRITE => 'forUpdate',
            LockMode::PESSIMISTIC_READ => 'forShare',
            LockMode::NONE, null => null,
            default => throw new NotConvertible('an optimistic lock: give a #[Version] to the entity'),
        };
    }

    public static function limit(?Expr $value): ?Expr
    {
        return $value instanceof Expr\ConstFetch && 'null' === $value->name->toLowerString() ? null : $value;
    }

    /** @return array<string, Expr> */
    private function pairs(Expr $array): array
    {
        if (null === self::limit($array)) {
            return [];
        }
        $pairs = [];
        foreach ($array instanceof Expr\Array_ ? $array->items : throw new NotConvertible('the criteria are in a variable') as $item) {
            $key = null === $item->key || $item->unpack ? null : $this->texts->value($item->key, []);
            if (!\is_string($key) || 1 !== preg_match('/^(?!__v\d+__$)\w+(\.\w+)*$/', $key)) {
                throw new NotConvertible('the criteria depend on the code');
            }
            $pairs[$key] = $item->value;
        }

        return $pairs;
    }

    private function condition(Builder $builder, string $path, Expr $value): void
    {
        if (null === self::limit($value)) {
            $builder->query->andWhere("$path IS NULL");

            return;
        }
        $name = 'p'.\count($builder->parameters);
        $builder->parameters[$name] = $value;
        $isList = $value instanceof Expr\Array_ || $this->project->types->isList($value);
        if (!$isList && !$this->project->types->isKnown($value)) {
            $builder->notes[\sprintf('"%s" is compared with a value whose type is not known: use in_array() for a list', substr($path, (int) strpos($path, '.') + 1))] = true;
        }
        $builder->query->andWhere($isList ? "$path IN (:$name)" : "$path = :$name");
    }

    /** `new PostRepository($db)`, for a repository read from the manager. */
    public static function repository(string $class, Expr $database): Expr
    {
        return new Expr\New_(new Name\FullyQualified($class), [new Arg(Context::copy($database))]);
    }
}
