# Benchmark against Doctrine ORM

Eyrie and Doctrine ORM run the same scenarios on the same PostgreSQL tables. Reproduce it with `make bench`.

## Results

Median time of one run, and peak memory of one run, on 10,000 users and 50,000 orders:

| Scenario | Eyrie | Doctrine | Ratio | Eyrie memory | Doctrine memory |
|---|---:|---:|---:|---:|---:|
| Build a query (no database) | 0.005 ms | 0.010 ms | 2.1x | 3.9 KB | 3.9 KB |
| Read 1,000 entities | 2.2 ms | 7.6 ms | 3.4x | 1.1 MB | 2.4 MB |
| Read 1,000 DTOs | 0.9 ms | 1.6 ms | 1.7x | 214 KB | 219 KB |
| Read 200 users with their orders | 2.4 ms | 10.1 ms | 4.2x | 1.0 MB | 2.2 MB |
| Read 1,000 orders with user and country | 5.8 ms | 14.9 ms | 2.6x | 1.7 MB | 3.5 MB |
| Filter on a collection (users with an order > 900) | 6.1 ms | 10.9 ms | 1.8x | 1.1 MB | 2.4 MB |
| Insert 1,000 entities | 6.0 ms | 134 ms | 22x | 1.8 MB | 2.2 MB |
| Update 1,000 rows: Eyrie set-based, Doctrine load and flush | 3.9 ms | 12.2 ms | 3.1x | 3.8 KB | 2.4 MB |
| Update 1,000 rows: both set-based | 2.4 ms | 2.6 ms | 1.1x | 3.8 KB | 2.8 KB |
| Change 10 of 1,000 loaded entities, then save | 2.5 ms | 11.7 ms | 4.7x | 1.1 MB | 2.4 MB |

## Reading the results

- **Reads are 2 to 4 times faster, with half the memory.** Eyrie hydrates rows one by one without an identity map or change tracking ([ADR 0001](adr/0001-positioning.md)), and sends each query in one round trip ([ADR 0011](adr/0011-statement-execution.md)).
- **Collections load with two queries** ([ADR 0009](adr/0009-relations.md)), where a Doctrine fetch join returns one row per order and deduplicates the users.
- **Writing a few changes is 3 to 5 times faster:** Doctrine's `flush()` compares every loaded entity, Eyrie only the tracked ones ([ADR 0010](adr/0010-writes.md)).
- **Inserts are 20 times faster:** Eyrie sends one statement for 1,000 entities of the same class, Doctrine one for each, as it reads each generated key ([ADR 0010](adr/0010-writes.md)).
- **The same statement costs the same:** both set-based updates run nearly identical SQL. Eyrie adds no overhead around it.
- **DTO projections are closest:** both ORMs read only the needed columns there.

## Method

- Doctrine ORM 3.8 and DBAL 4.6, with the configuration recommended for production: metadata and query caches, attribute mapping, native lazy objects.
- Eyrie with `autoReload` off, as in production ([ADR 0004](adr/0004-query-cache.md)).
- PHP 8.4.28 CLI with opcache, PostgreSQL 18, both in Docker on the same machine (WSL2).
- Before measuring, each scenario checks that both ORMs return the same number of results, or change the same number of rows.
- `EntityManager::clear()` runs after each Doctrine run, as a new HTTP request would start with an empty identity map.
- Eyrie and Doctrine runs alternate at every iteration: a side measured after the other would inherit its effects on the database, such as dead row versions after updates.
- Each value is the median of 100 runs (5,000 for query building, 30 for writes), after 3 warm-up runs.
- Memory is the peak of one run above the memory used before it.

Absolute times depend on the machine: compare the ratios. Not measured yet: PHP 8.5 and 8.6, and runtimes other than the CLI.
