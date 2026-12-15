---
title: Relaciones
description: Mapea las relaciones entre entidades, navega por ellas en las consultas y cárgalas.
source_blob: 34fbd74b643c
---

Eyrie mapea las relaciones many-to-one y one-to-many. Las consultas navegan por ellas con PHP simple, e `include()` las carga.

## Mapear relaciones

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\OneToMany;

#[Entity(table: 'orders')]
final class Order
{
    public int $id;
    public int $amount;
    public User $user;
}

#[Entity(table: 'users')]
final class User
{
    public int $id;
    public string $email;
    public ?Country $country;

    /** @var list<Order> */
    #[OneToMany(Order::class, mappedBy: 'user')]
    public array $orders;
}
```

- **Many-to-one:** una propiedad tipada con una entidad. Su columna es el nombre de la propiedad en snake case seguido de `_id`: `user_id`, `country_id`. `#[ManyToOne(column: 'owner_id')]` define otra columna. Un tipo nullable, como `?Country`, se mapea a una columna que admite `NULL`.
- **One-to-many:** una propiedad `array` con `#[OneToMany]`, que indica la entidad de la colección y la propiedad many-to-one de esa entidad que apunta de vuelta.
- **Clave primaria:** la propiedad `id`, o la propiedad marcada con `#[Id]`.

## Navegar en las consultas

Una closure sigue una relación many-to-one con `->` o `?->`. Eyrie añade un `LEFT JOIN` por cada relación de la ruta:

```php
$db->from(Order::class)->where(fn(Order $o) => $o->user->country?->code === 'GB');
```

Varias closures que navegan por la misma relación comparten un único join. `$u->country === null` compara la columna `country_id`.

Una colección se lee con las funciones de array de PHP:

| PHP | Significado | SQL |
|---|---|---|
| `array_any($u->orders, fn(Order $o) => $o->amount > 100)` | Al menos un pedido coincide | `EXISTS (...)` |
| `array_all($u->orders, fn(Order $o) => $o->amount < 100)` | Todos los pedidos coinciden, o no hay ninguno | `NOT EXISTS (...)` |
| `count($u->orders)` | Número de pedidos | `(SELECT COUNT(*) ...)` |

La closure que se pasa a `array_any()` y `array_all()` puede leer las entidades que la rodean:

```php
$db->from(User::class)->where(fn(User $u) => array_any($u->orders, fn(Order $o) => $o->amount > $u->age));
```

Las relaciones también se pueden usar en `orderBy()` y `select()`:

```php
$db->from(User::class)->select(fn(User $u) => ['email' => $u->email, 'orders' => count($u->orders)]);
```

## Cargar relaciones

Eyrie nunca carga una relación por sí solo. Una relación que no está cargada permanece sin inicializar, y leerla lanza un `Error`: no puede producirse una consulta oculta por entidad (el problema "N+1").

`include()` carga las relaciones junto con las entidades:

```php
// One query: the user and the country are joined
$orders = $db->from(Order::class)->include(fn(Order $o) => $o->user->country)->toList();

// Two queries: the users, then all their orders at once
$users = $db->from(User::class)->include(fn(User $u) => $u->orders)->toList();

// Several relations
$users = $db->from(User::class)->include(fn(User $u) => [$u->orders, $u->country])->toList();
```

Una colección se carga mediante una segunda consulta, `WHERE user_id = ANY(...)`, ordenada por clave primaria, sea cual sea el número de usuarios. Una relación many-to-one ausente vale `null`.

`select()` ignora `include()`, ya que solo lee las columnas que necesita.

## Límites actuales

- Las relaciones many-to-many y one-to-one, así como las claves compuestas, todavía no están soportadas.
- `include()` todavía no puede atravesar una colección, como el producto de cada pedido de un usuario.
- Una entidad relacionada compartida por varias filas es un objeto distinto en cada fila.
