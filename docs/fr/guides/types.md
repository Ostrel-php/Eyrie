---
title: Types des propriétés
description: "Ce qu'une propriété peut contenir : scalaires, enums, dates, JSON et objets valeur."
source_blob: 680e22bfe191
---

Le type d'une propriété indique comment elle est stockée. Rien n'est enregistré, et aucun type n'est nommé deux fois.

| Propriété | Colonne |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| backed enum | le type de ses valeurs |
| `\DateTimeImmutable`, `\DateTime`, et les classes qui les étendent, comme `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| une classe avec `fromString()` et `__toString()`, comme `Uuid` | `TEXT` |
| une classe portant `#[ValueObject]` | le type donné à sa factory, ou une colonne pour chaque propriété ([ci-dessous](#plusieurs-colonnes)) |

Les types de colonnes de ce tableau sont ceux de PostgreSQL. [MySQL et MariaDB](mysql.md#modifier-les-tables) et [SQLite](sqlite.md#modifier-les-tables) ont les leurs.

`#[Column(type: '...')]` choisit un autre type de colonne, comme `uuid` pour un `Uuid`. Une propriété de tout autre type lève une `Eyrie\Exception\MappingException` à la première utilisation de son entité, avec la classe et la propriété dans le message. La [règle PHPStan et `eyrie:lint`](code-tools.md#phpstan) la signalent plus tôt, là où une requête utilise l'entité. Avec `#[NotMapped]`, une propriété n'a pas de colonne : elle n'est ni lue ni écrite.

```php
use Eyrie\Mapping\Column;
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\NotMapped;
use Symfony\Component\Uid\Uuid;

#[Entity(table: 'articles')]
final class Article
{
    public private(set) int $id;

    #[Column(type: 'uuid')]
    public Uuid $reference;

    #[NotMapped]
    public ?string $preview = null;   // calculée en PHP, jamais stockée

    public function __construct(public string $title, public array $tags = [])
    {
    }
}
```

## JSON

Les exemples de cette section utilisent une entité `Product` avec une propriété `public array $options`.

Une propriété `array` est encodée et décodée par Eyrie. Une modification à l'intérieur du tableau est vue par `track()`. PostgreSQL ne conserve pas l'ordre des clés d'une colonne `JSONB` : utilisez `#[Column(type: 'json')]` lorsque c'est important. Un tableau vide est enregistré sous la forme `[]`.

Pour lire une clé dans une closure, déclarez une fois l'opérateur de PostgreSQL comme [fonction](database.md#fonctions-dans-les-closures) :

```php
use Eyrie\Mapping\SqlFunction;

final class Json
{
    #[SqlFunction(expression: '{0} ->> {1}')]
    public static function text(array $json, string $key): ?string
    {
        return isset($json[$key]) ? (string) $json[$key] : null;
    }
}

$db->from(Product::class)->where(fn(Product $p) => Json::text($p->options, 'color') === 'red');
```

Pour de nombreuses lignes, ajoutez un index sur l'entité :

```php
use Eyrie\Mapping\Index;

#[Entity(table: 'products')]
#[Index(expression: "(options ->> 'color')")]
final class Product
{
    // ...
}
```

Sur MySQL et MariaDB, l'expression s'écrit d'une autre manière : voir [Ce qui diffère de PostgreSQL](mysql.md#ce-qui-diffère-de-postgresql).

## Objets valeur

Une classe avec une méthode statique `fromString()` et un `__toString()` n'a besoin de rien : c'est le cas des classes `Uuid` et `Ulid` de Symfony. Pour une autre, `#[ValueObject]` nomme les deux côtés de la conversion :

```php
use Eyrie\Mapping\ValueObject;

#[ValueObject(from: 'fromCents', to: 'cents')]
final readonly class Money
{
    private function __construct(private int $cents)
    {
    }

    public static function fromCents(int $cents): self
    {
        return new self($cents);
    }

    public function cents(): int
    {
        return $this->cents;
    }
}
```

`from` est une méthode statique, `__construct`, ou une méthode d'une autre classe écrite `Class::method`. `to` est une méthode ou une propriété. Pour la classe d'une bibliothèque, l'attribut se place sur la propriété :

```php
use Brick\Math\BigDecimal;
use Eyrie\Mapping\Column;
use Eyrie\Mapping\ValueObject;
use Symfony\Component\Uid\Ulid;

#[ValueObject(from: 'of')]
#[Column(type: 'NUMERIC(10, 2)')]
public BigDecimal $weight;

#[ValueObject(from: '__construct', to: 'value')]
public Email $contact;

#[ValueObject(to: 'toRfc4122')]
#[Column(type: 'uuid')]
public Ulid $code;
```

Ici, `BigDecimal` vient de `brick/math`, `Ulid` de `symfony/uid`, et `Email` représente n'importe quelle classe dont le constructeur prend le texte et dont la propriété `value` le retourne.

Une classe est stockée de la même manière partout, afin qu'une valeur utilisée dans une closure soit aussi convertie. Ici, `Product::$price` est un `Money`, et `Product::$id` un `Uuid` :

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit est un Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

La base de données compare des valeurs, là où `===` compare l'identité de deux objets en PHP : écrivez `==` lorsque la closure doit aussi fonctionner en mémoire.

### Plusieurs colonnes

Sans argument, `#[ValueObject]` stocke chaque propriété de la classe dans sa propre colonne :

```php
use Eyrie\Mapping\Entity;
use Eyrie\Mapping\ValueObject;

enum Currency: string
{
    case Euro = 'EUR';
    case Dollar = 'USD';
}

#[ValueObject]
final readonly class Price
{
    public function __construct(public int $amount, public Currency $currency)
    {
    }
}

#[ValueObject]
final readonly class Address
{
    public function __construct(public string $street, public string $city)
    {
    }
}

#[Entity(table: 'orders')]
final class Order
{
    public private(set) int $id;

    public function __construct(
        public Price $total,         // total_amount, total_currency
        public Address $billing,     // billing_street, billing_city
        public ?Address $shipping,   // shipping_street, shipping_city
    ) {
    }
}
```

Les requêtes lisent ses propriétés sans jointure, et comparent, sélectionnent ou mettent à jour l'objet entier :

```php
$db->from(Order::class)->where(fn(Order $o) => $o->total->amount > 100 && $o->shipping?->city === 'Paris');
$db->from(Order::class)->where(fn(Order $o) => $o->total == $price);
$db->from(Order::class)->select(fn(Order $o) => $o->total)->toList();   // une liste de Price
$db->from(Order::class)->update(fn(Order $o) => ['total' => new Price($o->total->amount * 2, $o->total->currency)]);
```

- **Noms :** `#[Column(name: '...')]` à l'intérieur de l'objet valeur change la fin du nom de la colonne. Sur la propriété de l'entité, il change le début, et un nom vide le supprime.
- **Null :** `?Address` vaut null lorsque les colonnes de ses propriétés obligatoires le sont. Au moins une propriété doit être obligatoire.
- **Contenu :** un objet valeur peut en contenir d'autres, mais aucune entité : stockez le code d'un pays, ou gardez la relation dans l'entité.
- **Comparaisons :** l'objet entier est comparé avec `==` et `!=`. Pour trier, grouper ou agréger, nommez une propriété : `orderBy(fn(Order $o) => $o->total->amount)`. Pour une liste, écrivez `array_any($prices, fn(Price $p) => $o->total == $p)`.
- **Index :** `#[Index]` sur la propriété prend toutes ses colonnes, et `#[Index('shipping.city')]` sur la classe en prend une.
- **Nouvelles valeurs :** dans `update()`, les paramètres du constructeur doivent porter les noms des propriétés.
