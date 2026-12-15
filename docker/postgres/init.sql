CREATE TABLE countries (
    id    SERIAL PRIMARY KEY,
    code  TEXT NOT NULL,
    name  TEXT NOT NULL
);

INSERT INTO countries (code, name) VALUES ('GB', 'United Kingdom'), ('US', 'United States'), ('FI', 'Finland');

CREATE TABLE users (
    id          SERIAL PRIMARY KEY,
    email       TEXT NOT NULL,
    first_name  TEXT NOT NULL,
    last_name   TEXT NOT NULL,
    age         INT NOT NULL,
    status      TEXT NOT NULL,
    nickname    TEXT NULL,
    created_at  TIMESTAMPTZ NOT NULL,
    country_id  INT NULL REFERENCES countries (id)
);

INSERT INTO users (email, first_name, last_name, age, status, nickname, created_at, country_id) VALUES
('admin@example.com',  'Ada',   'Lovelace', 36, 'active',   'ada',  '2026-01-10 10:00:00+00', 1),
('alan@example.com',   'Alan',  'Turing',   41, 'active',   NULL,   '2026-03-05 09:30:00+00', 1),
('grace@example.com',  'Grace', 'Hopper',   85, 'disabled', 'amazing_grace', '2025-11-20 08:00:00+00', 2),
('linus@example.org',  'Linus', 'Torvalds', 17, 'pending',  NULL,   '2026-12-01 12:00:00+00', 3),
('ken%_@example.org',  'Ken',   'Thompson', 25, 'active',   'ken',  '2026-06-15 14:45:00+00', NULL);

CREATE TABLE orders (
    id         SERIAL PRIMARY KEY,
    user_id    INT NOT NULL REFERENCES users (id),
    amount     BIGINT NOT NULL,
    placed_at  TIMESTAMPTZ NOT NULL
);

CREATE INDEX ON users (country_id);
CREATE INDEX ON orders (user_id);

-- Ada: 2 orders, Alan: 1, Grace: none, Linus: 3, Ken: none
INSERT INTO orders (user_id, amount, placed_at) VALUES
(1, 120, '2026-02-01 10:00:00+00'),
(1, 80,  '2026-04-01 10:00:00+00'),
(2, 300, '2026-03-10 10:00:00+00'),
(4, 10,  '2026-12-02 10:00:00+00'),
(4, 20,  '2026-12-03 10:00:00+00'),
(4, 30,  '2026-12-04 10:00:00+00');

CREATE TABLE profiles (
    id       SERIAL PRIMARY KEY,
    user_id  INT NOT NULL UNIQUE REFERENCES users (id),
    bio      TEXT NOT NULL,
    version  INT NOT NULL
);

INSERT INTO profiles (user_id, bio, version) VALUES (1, 'First programmer', 1), (3, 'Compiler pioneer', 1);

CREATE TABLE tags (
    id    SERIAL PRIMARY KEY,
    name  TEXT NOT NULL
);

INSERT INTO tags (name) VALUES ('math'), ('kernel'), ('compiler');

CREATE TABLE user_tags (
    user_id  INT NOT NULL REFERENCES users (id),
    tag_id   INT NOT NULL REFERENCES tags (id),
    PRIMARY KEY (user_id, tag_id)
);

CREATE INDEX ON user_tags (tag_id);

-- Ada: math, Alan: math and compiler, Grace: compiler, Linus: kernel, Ken: none
INSERT INTO user_tags (user_id, tag_id) VALUES (1, 1), (2, 1), (2, 3), (3, 3), (4, 2);
