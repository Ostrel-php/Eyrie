<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Attribute;

use Eyrie\Bridge\Symfony\ValueResolver\EntityValueResolver;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;

/**
 * How an entity of a controller argument is found from the parameters of the route. Without it, its primary key is the
 * parameter named as the argument, or `id`, and `{slug:post}` finds the argument `$post` by its property `slug`.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class MapEntity extends ValueResolver
{
    /**
     * @param string|null           $id       the parameter of the route holding the primary key, such as `post_id`
     * @param array<string, string> $mapping  properties of the entity by parameter of the route, instead of the primary key:
     *                                        `['slug' => 'slug']`
     * @param string|null           $message  the message of the 404 when no entity is found, shown in development
     * @param bool                  $disabled leaves the argument to the other resolvers
     * @param list<string>          $include  the relations to load with the entity: `['author', 'comments.author']`
     */
    public function __construct(
        public readonly ?string $id = null,
        public readonly array $mapping = [],
        public readonly ?string $message = null,
        bool $disabled = false,
        public readonly array $include = [],
    ) {
        parent::__construct(EntityValueResolver::class, $disabled);
    }
}
