<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Symfony\Security;

use Eyrie\Bridge\Entities;
use Eyrie\Database;
use Eyrie\Document\DocumentStore;
use Eyrie\Exception\LogicException;
use Eyrie\Hydrator;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Loads the user of the application from its entity, or its document: the provider `eyrie` of `security.yaml`. It reads the
 * users of every tenant, since the tenant usually comes from the user.
 *
 * @template T of UserInterface
 *
 * @implements UserProviderInterface<T>
 */
final readonly class EntityUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    private Database|DocumentStore $db;

    /**
     * Created from `security.yaml`, or by a provider of the application that calls this one.
     *
     * @param Database|DocumentStore $db               read for every tenant
     * @param class-string<T>        $class            the entity, or the document, of the users
     * @param string                 $property         the property holding their identifier, such as `email`
     * @param string|null            $passwordProperty the property holding the hash of their password, to write a new one when the
     *                                                 algorithm changes: null to keep the previous hash
     */
    public function __construct(Database|DocumentStore $db, private string $class, private string $property, private ?string $passwordProperty = null)
    {
        $this->db = $db->allTenants();
        if (null !== $passwordProperty && !Entities::isWritable($class, $passwordProperty)) {
            throw new LogicException("The password_property of the user provider names {$class}::\${$passwordProperty}, which is not a property stored in a column");
        }
    }

    /**
     * The user with this identifier.
     *
     * @param string $identifier the value of the property, such as an email
     *
     * @throws UserNotFoundException when no user has it
     * @throws LogicException        when several users have it
     */
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $value = Entities::value($this->class, $this->property, $identifier, exact: true);
        $users = null === $value ? [] : Entities::users($this->db, $this->class, [$this->property => $value], 2);
        if (1 < \count($users)) {
            throw new LogicException("Several {$this->class} have the same \${$this->property}: a user is identified by a unique property, among all the tenants");
        }

        return $users[0] ?? throw self::notFound($identifier);
    }

    /**
     * The user of the session, read again by primary key.
     *
     * @param UserInterface $user the user as it was in the session
     *
     * @throws UnsupportedUserException when it is of another class
     * @throws UserNotFoundException    when it was deleted
     */
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof $this->class) {
            throw new UnsupportedUserException(\sprintf('%s does not load %s', self::class, $user::class));
        }
        $key = [];
        foreach (Entities::keys($this->class) as $property) {
            $key[$property] = Hydrator::read($user, $property) ?? throw new LogicException("The {$this->class} of the session has no \${$property}: its __serialize() must keep the primary key");
        }

        return Entities::users($this->db, $this->class, $key)[0] ?? throw self::notFound($user->getUserIdentifier());
    }

    /**
     * Whether this provider loads the users of a class.
     *
     * @param string $class the class of a user
     */
    public function supportsClass(string $class): bool
    {
        return is_a($class, $this->class, true);
    }

    /**
     * Writes a password hashed again, in its column alone. Does nothing without a password property.
     *
     * @param PasswordAuthenticatedUserInterface $user              the user, which receives the hash
     * @param string                             $newHashedPassword the new hash
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (null === $this->passwordProperty || !$user instanceof $this->class) {
            return;
        }
        Entities::write($this->db, $user, $this->passwordProperty, $newHashedPassword);
    }

    private static function notFound(string $identifier): UserNotFoundException
    {
        $exception = new UserNotFoundException("User \"$identifier\" not found.");
        $exception->setUserIdentifier($identifier);

        return $exception;
    }
}
