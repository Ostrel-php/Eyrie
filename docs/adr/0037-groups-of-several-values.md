# ADR 0037: Groups of several values

- **Status:** Accepted
- **Date:** 2026-12-26
- **Version:** 1.2.0

## Context

`groupBy()` takes a closure that returns the key of a group ([ADR 0012](0012-aggregates.md)), and this key had one value. A report by status and country, or by customer and month, had to concatenate them, or to group in PHP. `GROUP BY` on several columns is common in the applications that use Doctrine, and the porting ([ADR 0036](0036-porting-from-doctrine.md)) could not convert these queries.

LINQ groups by an anonymous object, `group o by new { o.Status, o.Country }`, whose properties are then read from `Key`. PHP has no anonymous object with values, and has arrays.

## Decision

```php
$db->from(Order::class)->groupBy(
    fn(Order $o) => ['status' => $o->status, 'country' => $o->user->country?->code],
    fn(array $key, array $orders) => ['status' => $key['status'], 'country' => $key['country'], 'total' => array_sum(array_column($orders, 'amount'))],
);
// SELECT status, country, SUM(amount) ... GROUP BY 1, 2 ORDER BY 1, 2
```

1. **The key closure returns an array of values,** with names or positions. The result closure reads them from its first parameter: `$key['status']`, `$key[0]`. PHPStan infers the shape of this array, and reports a wrong name.
2. **Two rows are in the same group when all their values are equal,** null included, as `===` on two arrays says.
3. **The groups are ordered by the values of the key, in turn,** without `orderBy()` and for equal results.
4. **The whole array is not a value.** A result returns the values of the key one by one: `[$key]` is refused, with a message that gives the name of a value.

| Option | Assessment |
|---|---|
| **An array returned by the key closure** | No new API, and the closure keeps its meaning in PHP |
| One parameter for each value in the result closure | Shorter, but the closure no longer has the meaning that it has in PHP on the array |
| An object, `new Key($o->status, $o->country)` | A class to write for each query, and two objects are not equal with `===` |
| Several key closures | The closures of the results cannot tell which parameters are the keys |

## Consequences

- A key of one value works as before.
- A value object of several columns is not a key: the closure returns its properties, which now can be several.
