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

In each cell, Eyrie is first, Doctrine second, with 4 requests at a time. The measures come from the **Benchmark** workflow, on a runner of GitHub Actions: anyone can run it again, and compare the ratios. The times themselves depend on the processor of the runner.

### php-fpm and nginx

| Request | Processor time of PHP | Ratio | Processor time of PostgreSQL | Requests per second | Median response | Memory |
|---|---:|---:|---:|---:|---:|---:|
| Symfony alone | 1.06 / 1.10 ms | 1.0x | 0.01 / 0.01 ms | 2,205 / 2,163 | 1.6 / 1.6 ms | 0.5 / 0.5 MB |
| Order with customer, lines and products | 10.08 / 11.01 ms | 1.1x | 16.40 / 16.40 ms | 135 / 131 | 29.1 / 30.0 ms | 0.6 / 0.7 MB |
| Export 500 orders with lines and products | 31.32 / 74.34 ms | 2.4x | 33.83 / 37.57 ms | 57 / 34 | 69.6 / 116.4 ms | 3.6 / 8.5 MB |
| Product with categories, rating and reviews | 10.19 / 11.18 ms | 1.1x | 19.09 / 19.07 ms | 123 / 120 | 32.0 / 32.7 ms | 0.6 / 0.7 MB |
| Orders of a customer | 9.36 / 10.10 ms | 1.1x | 14.42 / 14.63 ms | 152 / 146 | 25.5 / 26.8 ms | 0.5 / 0.7 MB |
| Products of a category, paginated | 9.84 / 10.28 ms | 1.0x | 23.25 / 23.03 ms | 112 / 111 | 35.1 / 35.6 ms | 0.6 / 0.7 MB |
| All categories with their number of products | 10.31 / 11.98 ms | 1.2x | 42.28 / 42.14 ms | 72 / 70 | 55.0 / 56.9 ms | 0.7 / 0.7 MB |
| Search in the product names | 10.29 / 10.96 ms | 1.1x | 112.68 / 113.61 ms | 31 / 31 | 142.5 / 148.0 ms | 0.6 / 0.7 MB |
| Sales of a month by status | 9.45 / 10.05 ms | 1.1x | 24.24 / 24.54 ms | 110 / 107 | 35.9 / 36.9 ms | 0.5 / 0.7 MB |
| Ten best sellers of a month | 10.14 / 10.99 ms | 1.1x | 309.83 / 307.75 ms | 12 / 12 | 321.0 / 324.6 ms | 0.6 / 0.7 MB |
| Sales of six months by month | 9.49 / 10.42 ms | 1.1x | 191.68 / 189.93 ms | 19 / 20 | 204.5 / 202.5 ms | 0.5 / 0.7 MB |
| Change a price | 9.42 / 10.14 ms | 1.1x | 10.80 / 10.63 ms | 175 / 169 | 22.6 / 23.0 ms | 0.5 / 0.7 MB |
| Place an order of 3 products | 10.78 / 12.31 ms | 1.1x | 18.89 / 19.81 ms | 121 / 112 | 32.5 / 35.1 ms | 0.6 / 0.7 MB |
| Import 200 reviews | 14.45 / 39.78 ms | 2.8x | 39.36 / 85.23 ms | 69 / 29 | 57.2 / 134.1 ms | 1.4 / 1.7 MB |

### FrankenPHP, worker mode

| Request | Processor time of PHP | Ratio | Processor time of PostgreSQL | Requests per second | Median response | Memory |
|---|---:|---:|---:|---:|---:|---:|
| Symfony alone | 0.31 / 0.31 ms | 1.0x | 0.00 / 0.00 ms | 8,181 / 8,119 | 0.4 / 0.4 ms | 3.3 / 3.3 MB |
| Order with customer, lines and products | 0.76 / 0.86 ms | 1.1x | 1.02 / 1.15 ms | 1,795 / 1,562 | 2.1 / 2.3 ms | 3.4 / 3.3 MB |
| Export 500 orders with lines and products | 18.64 / 58.96 ms | 3.2x | 10.55 / 13.54 ms | 133 / 54 | 29.2 / 73.0 ms | 5.4 / 10.1 MB |
| Product with categories, rating and reviews | 0.89 / 1.09 ms | 1.2x | 1.35 / 1.37 ms | 1,542 / 1,374 | 2.4 / 2.7 ms | 3.6 / 5.1 MB |
| Orders of a customer | 0.61 / 0.68 ms | 1.1x | 0.37 / 0.38 ms | 3,003 / 2,817 | 1.2 / 1.3 ms | 3.6 / 6.9 MB |
| Products of a category, paginated | 0.81 / 0.96 ms | 1.2x | 3.26 / 3.14 ms | 872 / 860 | 4.5 / 4.5 ms | 3.6 / 6.9 MB |
| All categories with their number of products | 1.77 / 2.83 ms | 1.6x | 18.16 / 18.08 ms | 192 / 184 | 20.2 / 21.2 ms | 3.6 / 5.9 MB |
| Search in the product names | 1.56 / 1.86 ms | 1.2x | 68.64 / 70.44 ms | 55 / 54 | 86.9 / 88.4 ms | 2.7 / 6.8 MB |
| Sales of a month by status | 0.62 / 0.80 ms | 1.3x | 7.02 / 7.41 ms | 473 / 449 | 8.0 / 8.6 ms | 3.6 / 5.5 MB |
| Ten best sellers of a month | 1.80 / 2.12 ms | 1.2x | 230.75 / 230.29 ms | 17 / 17 | 236.5 / 237.1 ms | 3.0 / 5.7 MB |
| Sales of six months by month | 1.37 / 1.76 ms | 1.3x | 109.24 / 105.34 ms | 35 / 35 | 112.1 / 109.0 ms | 3.2 / 6.0 MB |
| Change a price | 0.63 / 0.68 ms | 1.1x | 0.31 / 0.28 ms | 2,978 / 2,998 | 1.2 / 1.1 ms | 3.6 / 5.9 MB |
| Place an order of 3 products | 1.22 / 1.74 ms | 1.4x | 1.51 / 2.15 ms | 1,272 / 919 | 2.9 / 4.0 ms | 3.5 / 4.8 MB |
| Import 200 reviews | 5.09 / 20.44 ms | 4.0x | 15.93 / 39.45 ms | 175 / 63 | 21.5 / 60.7 ms | 5.7 / 5.3 MB |

### What it shows

- **The more entities a request handles, the more the ORM matters.** The export of 500 orders with their customers, lines and products, about 4,000 objects, takes 2.4 to 3.2 times less processor time with Eyrie, and less than half the memory. The import of 200 reviews takes 2.8 to 4 times less, and less than half the time of PostgreSQL, with one `INSERT` instead of 200.
- **On a page that reads a few rows, the difference is small:** Doctrine uses up to 30% more processor time in PHP, and up to 60% more to list the categories or 40% more to place an order in worker mode. Most of the response is the work of PostgreSQL, the same for both.
- **On php-fpm, the connection costs more than the ORM.** Each request opens one: about 9 ms of processor time in PHP and 14 ms in PostgreSQL on the runner, that worker mode spends once. Choosing the runtime brings more than choosing the ORM there. Since 0.3.0, the `persistent` option keeps the connection: measured apart on a development machine, on the orders of a customer, Eyrie went from 200 to 1,750 requests per second on php-fpm, with 5 times less processor time in PHP and 18 times less in PostgreSQL.
- **PostgreSQL works as much for both:** the statements are equivalent. A search in the names of 100,000 products, the ten best sellers of a month or the sales of six months are slow with both: they need an index or a summary table, not another ORM.

The first run of this application showed Eyrie 17 times slower than Doctrine to list the categories with their number of products, and a sum that failed on a `BIGINT` column. Both were fixed in 0.2.2.

### How it is measured

- **One server at a time:** each application is started alone on one runtime, measured, then stopped. Only PostgreSQL stays up. The order alternates at each round.
- **Processor time:** the one used by the container of the application, and by the one of PostgreSQL, divided by the number of requests.
- **Best of 5 rounds of 3 seconds:** a runner is a shared virtual machine. Other programs can only add time to a measure, so that the least disturbed round is the closest to the cost of the request. The report still warned that the machine was slowed down by up to 1.3 times during the measures of php-fpm.
- **Both applications on the same machine:** php-fpm and the worker mode run in two parallel jobs, each one measuring both applications. A ratio compares two measures of one machine.
- The requests are the same for both, from a fixed random seed, sent by a third container.
- Eyrie from `main` after 0.12.2, on 25 December 2026, and Doctrine ORM 3 (`^3.8`) with DBAL 4, with the production setup of their Flex recipes. PHP 8.5 with opcache, FrankenPHP 1.14.1, PostgreSQL 18 with `synchronous_commit` off, on a standard runner of GitHub Actions for public repositories (4 processors).

Reproduce it with `make shop`, then `make shop-bench`, or with the **Benchmark** workflow of the repository, which runs both benchmarks on a runner of GitHub Actions: by hand, and for each release.

## Documents of MongoDB

The [document mapper](guides/documents.md) and Doctrine MongoDB ODM run the same scenarios on the same collections: 10,000 orders, with an embedded address and 3 lines each, and 2,000 customers. Reproduce it with `make bench-documents`.

Median time of one run, and peak memory of one run, measured on 27 December 2026:

| Scenario | Eyrie | Doctrine | Ratio | Eyrie memory | Doctrine memory |
|---|---:|---:|---:|---:|---:|
| Build a query (no database) | 0.004 ms | 0.002 ms | 0.5x | 5.8 KB | 4.0 KB |
| Read 1,000 documents | 7.1 ms | 17.3 ms | 2.4x | 4.0 MB | 7.4 MB |
| Read 1,000 DTOs (Doctrine: arrays, mapped by hand) | 2.7 ms | 1.8 ms | 0.7x | 633 KB | 1.0 MB |
| Read 1,000 orders with their customer | 10.1 ms | 22.5 ms | 2.2x | 5.8 MB | 6.5 MB |
| Filter on the elements of a list | 1.5 ms | 2.8 ms | 1.8x | 517 KB | 957 KB |
| Ten best sellers | 16.6 ms | 14.8 ms | 0.9x | 25.2 KB | 8.0 KB |
| Insert 1,000 documents | 6.9 ms | 7.1 ms | 1.0x | 1.5 MB | 3.2 MB |
| Update 1,000 documents: both in one command | 9.0 ms | 8.0 ms | 0.9x | 6.9 KB | 4.8 KB |
| Change 10 of 1,000 loaded documents, then save | 11.3 ms | 16.2 ms | 1.4x | 4.0 MB | 6.0 MB |

- **Reading documents is 1.8 to 2.4 times faster:** Doctrine keeps an identity map and a collection object for each list, Eyrie returns plain objects and arrays.
- **DTOs are slower, by 0.9 ms for 1,000 results.** Eyrie sends an aggregation whose fields are computed by the server, and most of the difference is there: the same `find` command, sent without any mapper, takes 1.6 ms with computed fields and 1.3 ms with plain ones, against 2.1 ms for the aggregation.
- **The best sellers are 12% slower:** Eyrie copies the list in each document before unwinding it, so that the closures can still read the whole document.
- **Writes take about the same time.** Both send one command for 1,000 insertions. Eyrie runs it in a transaction, Doctrine does not by default.

The method is the one of the ORM above, with Doctrine MongoDB ODM 2.17 (metadata cache, hydrators generated once, native lazy objects), `mongodb/mongodb` 2.6, the `mongodb` extension 2.5 and MongoDB 9.0, as a replica set of one server whose data is in memory.
