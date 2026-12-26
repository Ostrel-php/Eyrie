# ADR 0032: Entities in controllers, validation and authentication

- **Status:** Accepted
- **Date:** 2026-12-25
- **Version:** 1.1.0

## Context

The Symfony bundle and the Laravel provider of [ADR 0013](0013-integrations.md) give the `Database`, the cache warm-up, the commands and the profiler. An application that comes from Doctrine or Eloquent meets three gaps in its first controller:

- **Entities from the route:** `public function show(Post $post)`. Symfony needs a value resolver for it, which `doctrine/doctrine-bundle` provides with [`#[MapEntity]`][map-entity]. Laravel resolves only the classes that implement `UrlRoutable`, the Eloquent models; an explicit binding takes one line, `Route::bind()`.
- **Uniqueness:** "this email is already used". Symfony has [`UniqueEntity`][unique-entity] in its Doctrine bridge, and nothing without Doctrine. Laravel has the `unique` and `exists` rules, which read tables by name through its own connection: they do not know the properties of an entity, nor its tenant.
- **Authentication:** the user is an entity. Symfony needs a [user provider][symfony-providers], which the Doctrine bridge gives as `entity`. Laravel needs a [`UserProvider`][laravel-providers], which Eloquent gives as `eloquent`; its `database` driver returns a `GenericUser`, not the entity.

The tenant and the filters depend on the request ([ADR 0027](0027-query-filters.md), [ADR 0028](0028-native-filters.md)): a shared service cannot hold them in worker mode.

## Decision

### Symfony

1. **`EntityValueResolver`,** registered by the bundle, resolves a controller argument whose type is an entity of Eyrie. Its primary key comes from the parameter of the route named as the argument (`/posts/{post}`), or `id`, and `{slug:post}` gives another property. The attribute `#[MapEntity]` of Eyrie gives another one (`id: 'post_id'`), a mapping of route attributes to properties (`mapping: ['slug' => 'slug']`), or disables the resolver for the argument. A missing entity gives a 404, or `null` when the argument can be null. The parameter `id` alone may be about something else: it is read after the resolvers that an application wrote for its entities (priority -10), while the other forms come before the attributes of the request (110). The classes that are not entities of Eyrie are left to the other resolvers, such as the one of Doctrine during a migration.
2. **`UniqueEntity`,** a constraint of the class, checks that no other entity has the same values for its properties (`fields: ['email']`), with the options of the one of Doctrine that apply: `message`, `errorPath`, `ignoreNull`. The entity itself is recognized by its primary key, which the constraint refuses to check. It reads the rows as the unique key of the database does: without the filters, with the soft deleted ones unless the `#[Unique]` leaves them out, and in every tenant with `allTenants: true`.
3. **The user provider `eyrie`:** `providers: { users: { eyrie: { class: App\Entity\User, property: email } } }`. It loads the user by this property, refreshes it by primary key, and implements `PasswordUpgraderInterface` when `password_property` names the property of the hash, which it writes alone.
4. **The database of the request:** the resolver and the constraint read the `Database` service, or the service named by the option `request_database`, which the application defines as a copy for the tenant or the filters of the request, with `shared: false`. It is fetched for each argument and each validation, never kept.
5. **The user provider reads every tenant:** the tenant usually comes from the user. Its property must then be unique among the tenants: two users found throw a `LogicException`. The user comes with the relation that holds its tenant, so that `forTenant($user->tenant)` works.

### Laravel

6. **The user provider `eyrie`:** `'providers' => ['users' => ['driver' => 'eyrie', 'model' => User::class]]`, registered when the authentication of Laravel is there. The entity implements `Authenticatable`; the names that it returns (`getAuthPasswordName()`, `getRememberTokenName()`) are names of properties, the one of `getAuthIdentifierName()` included. The remember token and a password hashed again are written alone. It reads every tenant, and two users found throw, as in Symfony.
7. **The rules `Unique` and `Exists`:** `new Unique(User::class, 'email', ignore: $user)`, `new Exists(Post::class, 'slug')`, with the messages of the `unique` and `exists` rules of Laravel. They read the `Database` singleton, or the one given; `Unique` reads the rows as `UniqueEntity` does.
8. **The values of a request are converted strictly** to the type of the property, for both frameworks: `abc` is not an `int`, nor the number `0` a text. A value that cannot be converted, or that the database refuses, matches nothing: a 404, or a violation. A date is in the time zone of PHP unless it has its own. An integer may be written `012` for the rules, as for the validators of the frameworks, and in one way only for the identifier of a user, by which the failed logins are counted.
9. **No route binding:** `Route::bind('post', fn (string $id) => $db->from(Post::class)->where(fn (Post $p) => $p->id === (int) $id)->first() ?? abort(404))` is one line, which the guide shows. A helper would only rename it.

### Not in this version

- **Messenger middleware:** `Database` opens the connection again when a worker finds it lost (ADR 0005), and a handler that needs a transaction calls `$db->transaction()`. A middleware would only save that call.
- **A form type for entities,** as `EntityType`: `ChoiceType` with the entities of a query, a `choice_value` and a `choice_label` does it, which the guide shows.
- Resolving several entities into a `list` argument from the route.

## Consequences

- `symfony/security-bundle` and `symfony/validator` become development dependencies; the application installs the ones it uses.
- The public API grows by `MapEntity`, `UniqueEntity`, the two user providers and the two Laravel rules, under `Eyrie\Bridge` ([ADR 0014](0014-public-api-and-compatibility.md)). The resolver, the validator of the constraint and the factory of the provider are internal: the framework calls them.

[map-entity]: https://symfony.com/doc/current/doctrine.html#doctrine-entity-value-resolver
[unique-entity]: https://symfony.com/doc/current/reference/constraints/UniqueEntity.html
[symfony-providers]: https://symfony.com/doc/current/security/user_providers.html
[laravel-providers]: https://laravel.com/docs/13.x/authentication#adding-custom-user-providers
