-- Deterministic data: the same identifiers and values on every machine. psql -v size=10 for ten times more data.
\set ON_ERROR_STOP on
\if :{?size} \else \set size 1 \endif
\set categories 500
SELECT (100000 * :size)::bigint AS products, (200000 * :size)::bigint AS customers, (1000000 * :size)::bigint AS orders, (1000000 * :size)::bigint AS reviews \gset
\timing on

TRUNCATE categories, products, customers, orders, order_lines, reviews, product_categories RESTART IDENTITY;
-- the data is consistent by construction: skip the foreign key checks
SET session_replication_role = replica;

INSERT INTO categories (name, parent_id)
SELECT CASE WHEN i <= 50 THEN 'Department ' ELSE 'Category ' END || lpad(i::text, 3, '0'), CASE WHEN i > 50 THEN 1 + i % 50 END
FROM generate_series(1, :categories) AS i;

INSERT INTO products (version, name, description, price, stock, active, created_at)
SELECT 1,
       (ARRAY['Red', 'Blue', 'Green', 'Black', 'White', 'Small', 'Large', 'Light', 'Solid', 'Smart'])[1 + i % 10] || ' '
           || (ARRAY['Chair', 'Table', 'Lamp', 'Desk', 'Shelf', 'Sofa', 'Mirror', 'Clock', 'Carpet', 'Vase', 'Bench', 'Stool', 'Cabinet'])[1 + i % 13] || ' ' || i,
       repeat('A solid piece of furniture, made to last. ', 1 + i % 8),
       500 + (i::bigint * 7919) % 99500, 1000000, i % 20 <> 0,
       '2022-01-01'::timestamptz + (i * 20 / :size || ' minutes')::interval
FROM generate_series(1, :products) AS i;

INSERT INTO product_categories (product_id, category_id)
SELECT i, 51 + (i * 7 + n * 101) % 450 FROM generate_series(1, :products) AS i, generate_series(1, 1 + i % 3) AS n;

INSERT INTO customers (email, name, phone, created_at)
SELECT 'customer' || i || '@example.com',
       (ARRAY['Ada', 'Alan', 'Grace', 'Linus', 'Ken', 'Barbara', 'Edsger', 'Margaret', 'Dennis', 'Radia'])[1 + i % 10] || ' Customer ' || i,
       CASE WHEN i % 3 = 0 THEN NULL ELSE '+33' || lpad(i::text, 9, '0') END,
       '2021-01-01'::timestamptz + (i * 10 / :size || ' minutes')::interval
FROM generate_series(1, :customers) AS i;

-- 1 to 5 lines for each order, and a total that matches them
INSERT INTO orders (customer_id, status, total, placed_at)
SELECT 1 + (i::bigint * 7919) % :customers, (ARRAY['pending', 'paid', 'shipped', 'shipped', 'shipped', 'shipped', 'cancelled'])[1 + i % 7],
       (SELECT SUM((1 + (i + n) % 3) * (500 + ((1 + (i::bigint * 31 + n * 7907) % :products) * 7919) % 99500)) FROM generate_series(1, 1 + i % 5) AS n),
       '2024-01-01'::timestamptz + (i::bigint * 90 / :size || ' seconds')::interval
FROM generate_series(1, :orders) AS i;

INSERT INTO order_lines (order_id, product_id, quantity, unit_price)
SELECT i, 1 + (i::bigint * 31 + n * 7907) % :products, 1 + (i + n) % 3, 500 + ((1 + (i::bigint * 31 + n * 7907) % :products) * 7919) % 99500
FROM generate_series(1, :orders) AS i, generate_series(1, 1 + i % 5) AS n;

INSERT INTO reviews (product_id, customer_id, rating, comment, created_at)
SELECT 1 + (i::bigint * 6151) % :products, 1 + (i::bigint * 104729) % :customers, 1 + (i * 3) % 5,
       CASE WHEN i % 4 <> 0 THEN 'Review ' || i || ': ' || repeat('works as expected. ', 1 + i % 5) END,
       '2024-01-01'::timestamptz + (i::bigint * 80 / :size || ' seconds')::interval
FROM generate_series(1, :reviews) AS i;

SET session_replication_role = DEFAULT;
VACUUM ANALYZE;
SELECT relname AS "table", to_char(n_live_tup, '999,999,999') AS rows, pg_size_pretty(pg_total_relation_size(relid)) AS size
FROM pg_stat_user_tables WHERE relname <> 'eyrie_migrations' ORDER BY n_live_tup DESC;
SELECT pg_size_pretty(pg_database_size(current_database())) AS database;
