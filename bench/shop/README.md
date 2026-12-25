# The same shop, with Eyrie and with Doctrine

Two Symfony 8.2 applications with the same routes, the same answers and the same PostgreSQL database. Only the ORM changes:

| Directory | Content |
|---|---|
| `shared/` | The routes, the DTOs and the `Shop` interface, used by both applications |
| `eyrie/` | The entities and `EyrieShop`, installed with the Flex recipe; the tables come from its migration |
| `doctrine/` | The entities and `DoctrineShop`, with the production setup of the Doctrine recipe |
| `data/seed.sql` | The data: always the same for a given size |
| `compare.php` | Sends the same requests to both applications, and checks that the answers are identical |
| `bench.sh`, `run.php`, `report.php` | Measure each application alone, then compare the results |

The six entities are `Category`, `Product`, `Customer`, `Order`, `OrderLine` and `Review`. They use the relations of both ORMs (foreign keys, collections, a link table, a tree), an enum, a version for optimistic locking, and nullable columns.

## The same way of writing

Both implementations use the object API of their ORM, and the same steps:

- **Reads:** Eyrie queries against the `QueryBuilder` of Doctrine, without a DQL or SQL string of a whole query. The same views are read as DTOs on both sides, and the same others as entities.
- **Writes:** entities that are loaded, changed and saved, in the same transactions.

They still differ where the ORMs do, each one then uses what it recommends:

- a collection is loaded by a second query in Eyrie (`include()`), and by a join in Doctrine (`addSelect()`);
- the imported reviews refer to their customer with `getReference()` in Doctrine, without reading it. Eyrie has no equivalent yet, and loads the 200 customers: this is in favor of Doctrine.

## Running it

From the root of the repository:

```bash
make shop          # both applications, with 5.5 million rows (800 MB): about 2 minutes
make shop-compare  # checks that both give the same answers
make shop-bench    # the benchmark: about 20 minutes
make shop-down     # removes everything, data included
```

`make shop SIZE=10` creates ten times more rows.

The **Benchmark** workflow of GitHub Actions runs it without a development machine: by hand from the Actions tab, with the number of rounds, and for each release tag. php-fpm and the worker mode run in two parallel jobs, each one measuring both applications on its machine; the report is in the summary of the run. Runners are shared virtual machines: compare the ratios of a run, not the times of two runs.

| URL | Application |
|---|---|
| http://localhost:8091 | Eyrie, php-fpm |
| http://localhost:8092 | Doctrine, php-fpm |
| http://localhost:8093 | Eyrie, FrankenPHP worker mode |
| http://localhost:8094 | Doctrine, FrankenPHP worker mode |

For example `/products?category=60&maxPrice=50000`, `/products/42`, `/orders/42`, `/customers/42/orders`, `/categories` or `/sales?from=2025-03-01&to=2025-04-01`.

## How it is measured

- **One server at a time:** `bench.sh` starts an application on one runtime, measures it, then stops it. Only PostgreSQL stays up. The order of both applications alternates at each round.
- **The processor time** used by the container of the application, and by the one of PostgreSQL, divided by the number of requests. It depends less than the response time on the other programs of the machine, but still does: the report keeps the best round of each application, as a disturbance can only add time.
- **A fixed computation** is timed before each measure: the report warns when the machine was slowed down meanwhile.

For one scenario or one runtime: `ROUNDS=3 RUNTIMES=worker make shop-bench BENCH_ARGS="--only=export --concurrency=1"`.

The results and what they mean are in [the benchmark page](../../docs/benchmark.md#in-a-symfony-application).
