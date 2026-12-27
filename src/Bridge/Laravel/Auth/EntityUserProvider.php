<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Laravel\Auth;

use Eyrie\Bridge\Entities;
use Eyrie\Database;
use Eyrie\Document\DocumentStore;
use Eyrie\Exception\InvalidArgumentException;
use Eyrie\Exception\LogicException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Support\Arrayable;

/**
 * Loads the user of the application from its entity, or its document: the driver `eyrie` of the providers of
 * `config/auth.php`. The class implements Authenticatable, whose names are the ones of its properties. It reads the users of
 * every tenant, since the tenant usually comes from the user.
 */
final readonly class EntityUserProvider implements UserProvider
{
    private Database|DocumentStore $db;

    /**
     * Created from `config/auth.php`, or by a provider of the application that calls this one.
     *
     * @param Database|DocumentStore        $db     read for every tenant
     * @param Hasher                        $hasher the hasher of Laravel, which checks the passwords
     * @param class-string<Authenticatable> $class  the entity, or the document, of the users
     */
    public function __construct(Database|DocumentStore $db, private Hasher $hasher, private string $class)
    {
        $this->db = $db->allTenants();
    }

    /**
     * The user with this identifier, null when there is none.
     *
     * @param mixed $identifier the value kept in the session, the one of getAuthIdentifier()
     *
     * @throws LogicException when getAuthIdentifierName() is not a property stored in a column
     */
    public function retrieveById($identifier): ?Authenticatable
    {
        // the name of a property, which does not depend on the user
        $property = new \ReflectionClass($this->class)->newInstanceWithoutConstructor()->getAuthIdentifierName();
        if (null === Entities::field($this->class, $property)) {
            throw new LogicException("getAuthIdentifierName() of {$this->class} returns $property, which is not a property stored in a column");
        }
        $id = Entities::value($this->class, $property, $identifier, exact: true);

        return null === $id ? null : Entities::users($this->db, $this->class, [$property => $id])[0] ?? null;
    }

    /**
     * The user with this identifier and this "remember me" token, null when there is none.
     *
     * @param mixed  $identifier the value kept in the cookie
     * @param string $token      the token kept in the cookie
     */
    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?Authenticatable
    {
        $user = $this->retrieveById($identifier);
        $expected = (string) $user?->getRememberToken();

        return '' !== $expected && hash_equals($expected, $token) ? $user : null;
    }

    /**
     * Writes the "remember me" token of a user, in its column alone.
     *
     * @param Authenticatable $user  the user, which receives the token
     * @param string          $token the new token
     */
    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token): void
    {
        $user->setRememberToken($token);
        if ('' !== (string) $user->getRememberTokenName()) { // Laravel has already given the token to the user
            Entities::write($this->db, $user, $user->getRememberTokenName(), $token);
        }
    }

    /**
     * The user with these values, null when there is none. A null value identifies nobody.
     *
     * @param array<string, mixed> $credentials the values by property, and the password, which is left to validateCredentials()
     *
     * @throws InvalidArgumentException when a value is a closure
     * @throws LogicException           when several users have them
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        $credentials = array_filter($credentials, static fn (string $name) => !str_contains($name, 'password'), \ARRAY_FILTER_USE_KEY);
        if ([] === $credentials) {
            return null;
        }
        $query = Entities::userQuery($this->db, $this->class);
        $list = false;
        foreach ($credentials as $property => $value) {
            if ($value instanceof \Closure) {
                throw new InvalidArgumentException("The credential $property is a closure on a query of Laravel, which Eyrie cannot run: give a value, or a list of values");
            }
            $value = $value instanceof Arrayable ? $value->toArray() : $value;
            $value = \is_array($value)
                ? array_values(array_filter(array_map(fn (mixed $item) => Entities::value($this->class, $property, $item, exact: true), $value), static fn (mixed $item) => null !== $item))
                : Entities::value($this->class, $property, $value, exact: true);
            if (null === $value) {
                return null; // a missing value identifies nobody
            }
            $list = $list || \is_array($value);
            $query = $query->wherePath($property, \is_array($value) ? 'in' : '=', $value);
        }

        $users = Entities::find($this->db, $query, [], 2);
        if (1 < \count($users)) {
            // several users may have the values of a list: an error would tell that they exist
            return $list ? null : throw new LogicException(\sprintf('Several %s have the same %s: a user is identified by unique properties, among all the tenants', $this->class, implode(', ', array_map(static fn (string $property) => '$'.$property, array_keys($credentials)))));
        }

        return $users[0] ?? null;
    }

    /**
     * Whether the password is the one of the user.
     *
     * @param Authenticatable      $user        the user found by its credentials
     * @param array<string, mixed> $credentials the ones given to Auth::attempt(), whose `password` is checked
     */
    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        $password = $credentials['password'] ?? null;
        $hash = (string) $user->getAuthPassword();

        return \is_string($password) && '' !== $hash && $this->hasher->check($password, $hash);
    }

    /**
     * Writes the password hashed again when the configuration of the hasher changed, in its column alone.
     *
     * @param Authenticatable      $user        the user, which receives the hash
     * @param array<string, mixed> $credentials the ones given to Auth::attempt(), with the `password`
     * @param bool                 $force       hashes it again in any case
     */
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
        $password = $credentials['password'] ?? null;
        if (!\is_string($password) || (!$force && !$this->hasher->needsRehash((string) $user->getAuthPassword()))) {
            return;
        }
        Entities::write($this->db, $user, $user->getAuthPasswordName(), $this->hasher->make($password));
    }
}
