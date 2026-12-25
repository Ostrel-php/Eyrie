# Benchmark against Doctrine ORM

Eyrie and Doctrine ORM run the same scenarios on the same PostgreSQL tables. Reproduce it with `make bench`, or with the **Benchmark** workflow of GitHub Actions.

## Results

Median time of one run, and peak memory of one run, on 10,000 users and 50,000 orders, measured on 25 December 2026:

| Scenario | Eyrie | Doctrine | Ratio | Eyrie memory | Doctrine memory |
|---|---:|---:|---:|---:|---:|
| Build a query (no database) | 0.008 ms | 0.010 ms | 1.3x | 4.8 KB | 3.9 KB |
| Read 1,000 entities | 2.0 ms | 5.7 ms | 2.9x | 1.1 MB | 2.4 MB |
| Read 1,000 DTOs | 0.7 ms | 1.3 ms | 1.7x | 215 KB | 219 KB |
| Read 200 users with their orders | 2.4 ms | 7.1 ms | 3.0x | 1.2 MB | 2.2 MB |
| Read 1,000 orders with user and country | 4.8 ms | 10.5 ms | 2.2x | 1.7 MB | 3.5 MB |
| Filter on a collection (users with an order > 900) | 5.0 ms | 7.9 ms | 1.6x | 1.1 MB | 2.4 MB |
| Insert 1,000 entities | 4.7 ms | 107 ms | 23x | 1.9 MB | 2.2 MB |
| Update 1,000 rows: Eyrie set-based, Doctrine load and flush | 2.8 ms | 8.7 ms | 3.2x | 4.2 KB | 2.4 MB |
| Update 1,000 rows: both set-based | 1.9 ms | 1.8 ms | 1.0x | 4.2 KB | 2.8 KB |
| Change 10 of 1,000 loaded entities, then save | 2.3 ms | 8.7 ms | 3.8x | 1.1 MB | 2.4 MB |

## Reading the results

- **Reads are 1.6 to 3 times faster, with half the memory.** Eyrie hydrates rows one by one without an identity map or change tracking ([ADR 0001](adr/0001-positioning.md)), and sends each query in one round trip ([ADR 0011](adr/0011-statement-execution.md)).
- **Collections load with two queries** ([ADR 0009](adr/0009-relations.md)), where a Doctrine fetch join returns one row per order and deduplicates the users.
- **Writing a few changes is 3 to 4 times faster:** Doctrine's `flush()` compares every loaded entity, Eyrie only the tracked ones ([ADR 0010](adr/0010-writes.md)).
- **Inserts are 20 times faster:** Eyrie sends one statement for 1,000 entities of the same class, Doctrine one for each, as it reads each generated key ([ADR 0010](adr/0010-writes.md)).
- **The same statement costs the same:** both set-based updates run nearly identical SQL, in the same time.
- **DTO projections are closest:** both ORMs read only the needed columns there.

## Method

- Doctrine ORM 3.8 and DBAL 4.6, with the configuration recommended for production: metadata and query caches, attribute mapping, native lazy objects.
- Eyrie with `autoReload` off, as in production ([ADR 0004](adr/0004-query-cache.md)).
- PHP 8.4.29 CLI with opcache, PostgreSQL 18, both in Docker on the same machine (WSL2).
- Before measuring, each scenario checks that both ORMs return the same number of results, or change the same number of rows.
- `EntityManager::clear()` runs after each Doctrine run, as a new HTTP request would start with an empty identity map.
- Eyrie and Doctrine runs alternate at every iteration: a side measured after the other would inherit its effects on the database, such as dead row versions after updates.
- Each value is the median of 100 runs (5,000 for query building, 30 for writes), after 3 warm-up runs.
- Memory is the peak of one run above the memory used before it.

Absolute times depend on the machine: compare the ratios. Not measured yet: PHP 8.5 and 8.6, and runtimes other than the CLI.

## In a Symfony application

The measures above isolate each operation. To see what remains of them in a real request, the same shop is written twice in [`bench/shop`](https://github.com/Ostrel-php/Eyrie/tree/main/bench/shop): two Symfony 8.2 applications with the same routes and the same database, one with Eyrie, the other with Doctrine. A script checks that both give exactly the same answers.

- **Data:** 5.5 million rows: 1,000,000 orders with 3,000,000 lines, 1,000,000 reviews, 200,000 customers, 100,000 products linked to 500 categories.
- **Same way of writing:** the closures of Eyrie against the `QueryBuilder` of Doctrine, the same DTOs, the same entities, the same transactions.

In each cell, Eyrie is first, Doctrine second, with 4 requests at a time.

### php-fpm and nginx

| Request | Processor time of PHP | Ratio | Processor time of PostgreSQL | Requests per second | Median response | Memory |
|---|---:|---:|---:|---:|---:|---:|
| Symfony alone | 0.49 / 0.53 ms | 1.1x | 0.00 / 0.00 ms | 4,536 / 4,239 | 0.7 / 0.8 ms | 0.5 / 0.5 MB |
| Order with customer, lines and products | 4.07 / 4.70 ms | 1.2x | 6.44 / 6.57 ms | 303 / 277 | 12.8 / 14.0 ms | 0.6 / 0.7 MB |
| Export 500 orders with lines and products | 10.53 / 29.02 ms | 2.8x | 14.03 / 15.65 ms | 135 / 77 | 28.6 / 50.3 ms | 3.5 / 8.5 MB |
| Product with categories, rating and reviews | 4.21 / 4.95 ms | 1.2x | 7.49 / 7.91 ms | 273 / 245 | 14.2 / 15.7 ms | 0.6 / 0.7 MB |
| Orders of a customer | 3.88 / 4.26 ms | 1.1x | 5.58 / 5.74 ms | 335 / 320 | 11.4 / 12.1 ms | 0.5 / 0.6 MB |
| Products of a category, paginated | 4.14 / 4.49 ms | 1.1x | 9.03 / 9.08 ms | 248 / 241 | 15.8 / 16.1 ms | 0.6 / 0.7 MB |
| All categories with their number of products | 4.39 / 5.11 ms | 1.2x | 15.87 / 15.88 ms | 166 / 160 | 23.6 / 24.3 ms | 0.7 / 0.7 MB |
| Search in the product names | 4.46 / 4.89 ms | 1.1x | 43.87 / 43.20 ms | 76 / 75 | 56.5 / 57.1 ms | 0.6 / 0.7 MB |
| Sales of a month by status | 3.91 / 4.43 ms | 1.1x | 8.67 / 8.90 ms | 254 / 242 | 15.0 / 15.9 ms | 0.5 / 0.6 MB |
| Change a price | 3.78 / 4.19 ms | 1.1x | 4.14 / 4.09 ms | 387 / 360 | 10.0 / 10.8 ms | 0.5 / 0.7 MB |
| Place an order of 3 products | 4.44 / 5.54 ms | 1.2x | 7.51 / 8.19 ms | 254 / 216 | 15.6 / 18.1 ms | 0.6 / 0.7 MB |
| Import 200 reviews | 5.59 / 20.46 ms | 3.7x | 16.89 / 38.95 ms | 152 / 47 | 25.8 / 85.1 ms | 1.5 / 1.7 MB |

### FrankenPHP, worker mode

| Request | Processor time of PHP | Ratio | Processor time of PostgreSQL | Requests per second | Median response | Memory |
|---|---:|---:|---:|---:|---:|---:|
| Symfony alone | 0.21 / 0.22 ms | 1.0x | 0.00 / 0.00 ms | 11,145 / 10,829 | 0.3 / 0.3 ms | 3.1 / 3.2 MB |
| Order with customer, lines and products | 0.48 / 0.57 ms | 1.2x | 0.57 / 0.61 ms | 2,648 / 2,450 | 1.4 / 1.5 ms | 3.2 / 3.0 MB |
| Export 500 orders with lines and products | 7.81 / 32.67 ms | 4.2x | 5.22 / 6.74 ms | 286 / 97 | 13.4 / 40.0 ms | 4.3 / 9.8 MB |
| Product with categories, rating and reviews | 0.56 / 0.74 ms | 1.3x | 0.78 / 0.84 ms | 2,366 / 1,953 | 1.6 / 1.9 ms | 3.2 / 5.0 MB |
| Orders of a customer | 0.38 / 0.46 ms | 1.2x | 0.22 / 0.21 ms | 4,377 / 4,015 | 0.8 / 0.9 ms | 3.3 / 6.2 MB |
| Products of a category, paginated | 0.50 / 0.64 ms | 1.3x | 1.83 / 1.87 ms | 1,359 / 1,283 | 2.8 / 3.0 ms | 3.4 / 5.7 MB |
| All categories with their number of products | 0.87 / 1.45 ms | 1.7x | 9.29 / 9.34 ms | 373 / 350 | 10.3 / 11.0 ms | 3.5 / 6.1 MB |
| Search in the product names | 0.94 / 1.22 ms | 1.3x | 33.72 / 34.56 ms | 112 / 109 | 42.5 / 43.3 ms | 2.0 / 7.4 MB |
| Sales of a month by status | 0.41 / 0.53 ms | 1.3x | 3.39 / 3.52 ms | 944 / 883 | 4.0 / 4.2 ms | 3.4 / 6.1 MB |
| Change a price | 0.41 / 0.46 ms | 1.1x | 0.18 / 0.17 ms | 4,456 / 4,233 | 0.8 / 0.8 ms | 3.4 / 5.6 MB |
| Place an order of 3 products | 0.69 / 1.23 ms | 1.8x | 0.84 / 1.39 ms | 2,212 / 1,138 | 1.7 / 3.5 ms | 3.5 / 4.6 MB |
| Import 200 reviews | 2.57 / 13.91 ms | 5.4x | 9.78 / 23.50 ms | 303 / 103 | 12.7 / 37.9 ms | 5.5 / 5.4 MB |

### What it shows

- **The more entities a request handles, the more the ORM matters.** The export of 500 orders with their customers, lines and products, about 4,000 objects, takes 3 to 4 times less processor time with Eyrie, and less than half the memory. The import of 200 reviews takes 4 to 5 times less, and less than half the time of PostgreSQL, with one `INSERT` instead of 200.
- **On a page that reads a few rows, the difference is small:** Doctrine uses 10 to 30% more processor time in PHP, and up to 80% more to read a list of 500 rows or to place an order. Most of the response is the work of PostgreSQL, the same for both.
- **On php-fpm, the connection costs more than the ORM.** Each request opens one: about 3 ms of processor time in PHP and 4 to 5 ms in PostgreSQL, that worker mode spends once. Choosing the runtime brings more than choosing the ORM there. Since 0.3.0, the `persistent` option keeps the connection: measured apart on the orders of a customer, Eyrie went from 200 to 1,750 requests per second on php-fpm, with 5 times less processor time in PHP and 18 times less in PostgreSQL.
- **PostgreSQL works as much for both:** the statements are equivalent. A search in the names of 100,000 products is slow with both: it needs an index, not another ORM.

The first run of this application showed Eyrie 17 times slower than Doctrine to list the categories with their number of products, and a sum that failed on a `BIGINT` column. Both were fixed in 0.2.2, and the results above include the fixes.

### How it is measured

- **One server at a time:** each application is started alone on one runtime, measured, then stopped. Only PostgreSQL stays up. The order alternates at each round.
- **Processor time:** the one used by the container of the application, and by the one of PostgreSQL, divided by the number of requests.
- **Best of 5 rounds of 3 seconds:** other programs were running on the machine. They can only add time to a measure, so that the least disturbed round is the closest to the cost of the request.
- The requests are the same for both, from a fixed random seed, sent by a third container.
- Eyrie 0.2.2, Doctrine ORM 3.8 and DBAL 4.6, with the production setup of their Flex recipes. PHP 8.5.13 with opcache, FrankenPHP 1.14, PostgreSQL 18 with its data in memory and `synchronous_commit` off, 4 processors, in Docker (WSL2).

Reproduce it with `make shop`, then `make shop-bench`, or with the **Benchmark** workflow of the repository, which runs both benchmarks on a runner of GitHub Actions: by hand, and for each release.
