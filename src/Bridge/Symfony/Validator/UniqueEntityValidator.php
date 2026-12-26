<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Validator;

use Eyrie\Bridge\Entities;
use Eyrie\Database;
use Eyrie\Exception\LogicException;
use Eyrie\Hydrator;
use Eyrie\Mapping\Metadata;
use Eyrie\Persister;
use Eyrie\Sql\SqlTranslator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/** @internal see UniqueEntity */
final class UniqueEntityValidator extends ConstraintValidator
{
    /** @param \Closure(): Database $database the database of the request, read for each validation */
    public function __construct(private readonly \Closure $database)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueEntity) {
            throw new UnexpectedTypeException($constraint, UniqueEntity::class);
        }
        if (null === $value) {
            return;
        }
        if (!\is_object($value) || !Entities::isEntity($value::class)) {
            throw new UnexpectedValueException($value, 'entity of Eyrie');
        }
        $meta = Metadata::for($value::class);
        self::check($meta, $constraint->fields);
        $db = ($this->database)();
        $db = $constraint->allTenants ? $db->allTenants() : $db;

        $values = [];
        $known = Hydrator::values($value);
        foreach ($constraint->fields as $property) {
            if (str_contains($property, '.')) { // in a value object
                $values[$property] = array_reduce(explode('.', $property), static fn (mixed $object, string $step): mixed => \is_object($object) ? Hydrator::read($object, $step) : null, $value);
            } elseif (\array_key_exists($property, $known) && !Hydrator::hides($value, $property, $known[$property])) {
                $values[$property] = $known[$property];
            } elseif (null !== $stored = self::stored($db, $value, $meta, $property)) {
                $values[$property] = $stored;
            } elseif ($property === $meta->tenant && !$constraint->allTenants) {
                continue; // given by insert(), and by the database to this check
            } else {
                $values[$property] = null;
            }
            if (null === $values[$property] && $constraint->ignoreNull) {
                return;
            }
        }
        if ([] === Entities::duplicates($db, $value::class, $values, $value)) {
            return;
        }
        $path = $constraint->errorPath ?? $constraint->fields[0];
        $invalid = $values[$path] ?? $values[$constraint->fields[0]] ?? null;
        $this->context->buildViolation($constraint->message)
            ->atPath($path)
            ->setParameter('{{ value }}', $this->formatValue($invalid, self::OBJECT_TO_STRING | self::PRETTY_DATE))
            ->setInvalidValue($invalid)
            ->setCode(UniqueEntity::NOT_UNIQUE_ERROR)
            ->addViolation();
    }

    /** @param list<string> $fields */
    private static function check(Metadata $meta, array $fields): void
    {
        foreach ($fields as $property) {
            if (!isset($meta->fields[$property]) && !isset($meta->objects[$property]) && 'many-to-one' !== ($meta->relations[$property]['kind'] ?? null)) {
                throw new ConstraintDefinitionException("#[UniqueEntity] of {$meta->class} names \${$property}, which is not a property stored in its table");
            }
        }
        if ([] === $fields || [] === array_diff($meta->keys, $fields)) {
            throw new ConstraintDefinitionException("#[UniqueEntity] of {$meta->class} needs at least one property, and cannot check the whole primary key: it tells the entity from the others");
        }
    }

    /** A relation that is not loaded, or that a filter hides: a reference to the entity that the row refers to. */
    private static function stored(Database $db, object $entity, Metadata $meta, string $property): ?object
    {
        if (!isset($meta->relations[$property])) {
            return null;
        }
        try {
            $key = Persister::key($entity, $db->dialect);
        } catch (LogicException) {
            return null; // not inserted yet
        }
        $target = $meta->relations[$property]['target'];
        $where = implode(' AND ', array_map(static fn (string $column) => "$column = ?", SqlTranslator::names('t0', $meta->keyColumns())));
        $row = $db->fetchAll(\sprintf('SELECT %s FROM "%s" t0 WHERE %s', implode(', ', SqlTranslator::names('t0', $meta->columns($property))), $meta->table, $where), $key)[0] ?? null;
        $i = 0;

        return null === $row || \in_array(null, $row, true) ? null : Hydrator::reference($target, Hydrator::id($target, $row, $i));
    }
}
