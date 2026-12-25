<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\ValueResolver;

use Eyrie\Bridge\Entities;
use Eyrie\Bridge\Symfony\Attribute\MapEntity;
use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Mapping\Metadata;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gives a controller the entity named by the route: see MapEntity.
 *
 * @internal
 */
final readonly class EntityValueResolver implements ValueResolverInterface
{
    /** @param \Closure(): Database $database the database of the request, read for each argument */
    public function __construct(private \Closure $database)
    {
    }

    /** @return list<object|null> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $class = $argument->getType();
        if (null === $class || !Entities::isEntity($class)) {
            return [];
        }
        /** @var class-string $class */
        $options = $argument->getAttributesOfType(MapEntity::class)[0] ?? new MapEntity();
        $mapping = [] !== $options->mapping ? $options->mapping : self::identifier($request, $argument, $class, $options->id);
        $values = [];
        foreach ($mapping as $attribute => $property) {
            $value = $request->attributes->get($attribute);
            if (!\is_int($value) && !\is_string($value)) {
                return []; // not in the route
            }
            if (!isset(Metadata::for($class)->fields[$property])) {
                throw new LogicException("#[MapEntity] maps the route to {$class}::\${$property}, which is not a property stored in a column");
            }
            $values[$property] = Entities::value($class, $property, $value);
        }
        if ([] === $values) {
            return [];
        }
        // a value of another type than the one of its property matches nothing
        $entity = \in_array(null, $values, true) ? null : Entities::find(($this->database)(), $class, $values)[0] ?? null;
        if (null === $entity && !$argument->isNullable()) {
            throw new NotFoundHttpException($options->message ?? "$class not found.");
        }

        return [$entity];
    }

    /**
     * The attribute of the route holding the primary key: the one given, the one named as the argument, then `id`.
     *
     * @param class-string $class
     *
     * @return array<string, string> property by attribute
     */
    private static function identifier(Request $request, ArgumentMetadata $argument, string $class, ?string $id): array
    {
        $attribute = $id ?? array_find([$argument->getName(), 'id'], $request->attributes->has(...));
        if (null === $attribute) {
            return [];
        }

        return [$attribute => Entities::id($class) ?? throw new LogicException("The primary key of $class has several columns: map the route to its properties with #[MapEntity(mapping: [...])]")];
    }
}
