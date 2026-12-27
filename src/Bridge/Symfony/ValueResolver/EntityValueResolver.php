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
use Eyrie\Document\DocumentStore;
use Eyrie\Document\Mapping\DocumentMetadata;
use Eyrie\Exception\LogicException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gives a controller the entity named by the route: see MapEntity. The bundle registers it twice: before the attributes of
 * the request, for what the route or the controller says of the argument, and after the resolvers of the application, for
 * the attribute `id` alone, which may be about something else.
 *
 * @internal
 */
final readonly class EntityValueResolver implements ValueResolverInterface
{
    /**
     * @param \Closure(): Database             $database  the database of the request, read for each argument
     * @param bool                             $guess     whether the attribute `id` is the primary key of an argument that has no #[MapEntity]
     * @param (\Closure(): DocumentStore)|null $documents the same for the documents, null without MongoDB
     */
    public function __construct(private \Closure $database, private bool $guess = false, private ?\Closure $documents = null)
    {
    }

    /** @return list<object|null> */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $class = $argument->getType();
        if (null === $class || $argument->isVariadic() || !Entities::isEntity($class)) {
            return [];
        }
        /** @var class-string $class */
        $options = $argument->getAttributesOfType(MapEntity::class)[0] ?? null;
        $given = $this->given($request, $argument, $class, $options);
        if ([] === $given) {
            return [];
        }
        $values = [];
        foreach ($given as $property => $value) {
            if (null === Entities::field($class, $property)) {
                throw new LogicException("The route is mapped to {$class}::\${$property}, which is not a property stored in a column, nor a relation to an entity whose primary key has a single one");
            }
            $values[$property] = Entities::value($class, $property, $value);
        }
        // a value of another type than the one of its property matches nothing
        $db = DocumentMetadata::isDocument($class)
            ? ($this->documents ?? throw new LogicException("$class is a document: set eyrie.documents to the URL of MongoDB"))()
            : ($this->database)();
        $query = $db->from($class);
        foreach ($options->include ?? [] as $path) {
            $query = $query->includePath($path);
        }
        $entity = \in_array(null, $values, true) ? null : Entities::find($db, $query, $values)[0] ?? null;
        if (null === $entity && !$argument->isNullable()) {
            throw new NotFoundHttpException($options->message ?? "$class not found.");
        }

        return [$entity];
    }

    /**
     * What the route gives for the argument.
     *
     * @param class-string $class
     *
     * @return array<string, mixed> values by property, empty when the route says nothing
     */
    private function given(Request $request, ArgumentMetadata $argument, string $class, ?MapEntity $options): array
    {
        $attributes = $request->attributes;
        /** @var array<string, string|array{string, string}> $mapping `{slug:post}` gives ['slug' => 'post'], `{s:post.slug}` ['s' => ['post', 'slug']] */
        $mapping = $attributes->get('_route_mapping', []);
        /** @var array<string, mixed> $parameters by their name in the route */
        $parameters = $attributes->get('_route_params', []);
        // the attributes first, which a listener may have decoded: they only lack the parameters grouped by argument
        $route = $attributes->all() + array_intersect_key($parameters, $mapping);
        $name = $argument->getName();
        if (null !== $options && [] !== $options->mapping) {
            $values = [];
            foreach ($options->mapping as $parameter => $property) {
                $values[$property] = $route[$parameter] ?? null;
            }

            return \in_array(null, $values, true) ? [] : $values; // a parameter that is not in the route
        }
        if (null !== $options?->id) {
            return isset($route[$options->id]) ? [self::id($class) => $route[$options->id]] : [];
        }
        if (null === $options && $this->guess) {
            if ([] !== $argument->getAttributesOfType(ValueResolver::class, ArgumentMetadata::IS_INSTANCEOF)) {
                return []; // it comes from somewhere else, such as #[MapQueryParameter]
            }

            return isset($route['id']) ? [self::id($class) => $route['id']] : [];
        }
        $values = [];
        foreach ($mapping as $parameter => $target) {
            [$target, $property] = \is_array($target) ? $target : [$target, $parameter];
            if ($target === $name) {
                $value = $attributes->get($name);
                $values[$property] = \is_array($value) ? $value[$property] ?? null : $value;
            }
        }
        if ([] !== $values) {
            return $values;
        }
        $value = $attributes->get($name) ?? (null === $options ? null : $route['id'] ?? null);

        return \is_scalar($value) ? [self::id($class) => $value] : [];
    }

    /** @param class-string $class */
    private static function id(string $class): string
    {
        return Entities::id($class) ?? throw new LogicException("The primary key of $class has several columns: map the route to its properties with #[MapEntity(mapping: [...])]");
    }
}
