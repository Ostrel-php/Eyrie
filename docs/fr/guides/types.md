---
title: Types des propriétés
description: "Ce qu'une propriété peut contenir : scalaires, enums, dates, JSON et objets valeur."
source_blob: 5b5fc8073ca4
---

Le type d'une propriété indique comment elle est stockée. Rien n'est à enregistrer, et aucun type n'est nommé deux fois.

| Propriété | Colonne |
|---|---|
| `int`, `float`, `bool`, `string` | `BIGINT`, `DOUBLE PRECISION`, `BOOLEAN`, `TEXT` |
| enum avec valeurs (backed enum) | le type de ses valeurs |
| `\DateTimeImmutable`, `\DateTime`, et les classes qui en héritent, comme `CarbonImmutable` | `TIMESTAMPTZ` |
| `array` | `JSONB` |
| une classe avec `fromString()` et `__toString()`, comme `Uuid` | `TEXT` |
| une classe avec `#[ValueObject]` | le type donné à sa fabrique |

`#[Column(type: '...')]` choisit un autre type de colonne, comme `uuid` pour un `Uuid`. Une propriété d'un autre type est refusée à la première utilisation de son entité.

## JSON

Une propriété `array` est encodée et décodée par Eyrie. Une modification à l'intérieur du tableau est vue par `track()`. PostgreSQL ne conserve pas l'ordre des clés d'une colonne `JSONB` : utilisez `#[Column(type: 'json')]` quand il compte. Un tableau vide est enregistré sous la forme `[]`.

Pour lire une clé dans une closure, déclarez une fois l'opérateur de PostgreSQL comme une [fonction](database.md) :

```php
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

Pour de nombreuses lignes, ajoutez un index : `#[Index(expression: "(options ->> 'color')")]`.

## Objets valeur

Une classe avec une méthode statique `fromString()` et un `__toString()` n'a besoin de rien : c'est le cas des classes `Uuid` et `Ulid` de Symfony. Pour une autre, `#[ValueObject]` nomme les deux sens de la conversion :

```php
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
#[ValueObject(from: 'of')]
#[Column(type: 'NUMERIC(10, 2)')]
public BigDecimal $weight;

#[ValueObject(from: '__construct', to: 'value')]
public Email $contact;

#[ValueObject(to: 'toRfc4122')]
#[Column(type: 'uuid')]
public Ulid $code;
```

Une classe est stockée partout de la même façon, ce qui permet de convertir aussi une valeur utilisée dans une closure :

```php
$db->from(Product::class)->where(fn(Product $p) => $p->price > $limit)->toList();   // $limit is a Money
$db->from(Product::class)->where(fn(Product $p) => $p->id == $uuid)->first();
```

La base de données compare des valeurs, là où `===` compare l'identité de deux objets en PHP : écrivez `==` quand la closure doit aussi fonctionner en mémoire. Une valeur répartie sur plusieurs colonnes, comme un montant et sa devise, n'est pas prise en charge.
