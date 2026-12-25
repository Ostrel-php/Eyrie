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
use Eyrie\Hydrator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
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
        $values = [];
        foreach ($constraint->fields as $property) {
            $values[$property] = Hydrator::read($value, $property);
            if (null === $values[$property] && $constraint->ignoreNull) {
                return;
            }
        }
        $database = ($this->database)();
        if ([] === Entities::others(Entities::find($database, $value::class, $values, 2), $value, $database)) {
            return;
        }
        $invalid = $values[$constraint->errorPath] ?? $values[$constraint->fields[0]];
        $this->context->buildViolation($constraint->message)
            ->atPath($constraint->errorPath ?? $constraint->fields[0])
            ->setParameter('{{ value }}', $this->formatValue($invalid, self::OBJECT_TO_STRING | self::PRETTY_DATE))
            ->setInvalidValue($invalid)
            ->setCode(UniqueEntity::NOT_UNIQUE_ERROR)
            ->addViolation();
    }
}
