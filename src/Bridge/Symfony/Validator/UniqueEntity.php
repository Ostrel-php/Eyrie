<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Validator;

use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint;

/**
 * No other entity has the same values for these properties: `#[UniqueEntity(['email'])]` on the entity. The check reads the
 * rows as the unique key of the database does: without the filters, and with the deleted ones unless the `#[Unique]` leaves
 * them out. A `#[Unique]` is still needed, as two requests can run this check at the same time.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final class UniqueEntity extends Constraint
{
    public const string NOT_UNIQUE_ERROR = '6d2d2c5e-4a0c-4c55-9a53-0a1f0e7c8f21';

    protected const array ERROR_NAMES = [self::NOT_UNIQUE_ERROR => 'NOT_UNIQUE_ERROR'];

    /**
     * @param non-empty-list<string> $fields     the properties whose values must be unique together, other than the whole
     *                                           primary key, which tells the entity from the others
     * @param string                 $message    the message of the violation, which can use `{{ value }}`
     * @param string|null            $errorPath  the property that receives the violation, the first of $fields by default
     * @param bool                   $ignoreNull whether an entity with a null in $fields is valid, as for a unique index
     * @param bool                   $allTenants whether the values are unique among all the tenants, such as the email that
     *                                           identifies a user, instead of the tenant of the request
     * @param list<string>|null      $groups     the validation groups, as for any constraint
     * @param mixed                  $payload    data of the application attached to the constraint
     */
    #[HasNamedArguments]
    public function __construct(
        public array $fields,
        public string $message = 'This value is already used.',
        public ?string $errorPath = null,
        public bool $ignoreNull = true,
        public bool $allTenants = false,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct(null, $groups, $payload);
    }

    /** @internal called by Symfony */
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
