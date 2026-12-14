CREATE TABLE users (
    id          SERIAL PRIMARY KEY,
    email       TEXT NOT NULL,
    first_name  TEXT NOT NULL,
    last_name   TEXT NOT NULL,
    age         INT NOT NULL,
    status      TEXT NOT NULL,
    nickname    TEXT NULL,
    created_at  TIMESTAMPTZ NOT NULL
);

INSERT INTO users (email, first_name, last_name, age, status, nickname, created_at) VALUES
('admin@example.com',  'Ada',   'Lovelace', 36, 'active',   'ada',  '2026-01-10 10:00:00+00'),
('alan@example.com',   'Alan',  'Turing',   41, 'active',   NULL,   '2026-03-05 09:30:00+00'),
('grace@example.com',  'Grace', 'Hopper',   85, 'disabled', 'amazing_grace', '2025-11-20 08:00:00+00'),
('linus@example.org',  'Linus', 'Torvalds', 17, 'pending',  NULL,   '2026-12-01 12:00:00+00'),
('ken%_@example.org',  'Ken',   'Thompson', 25, 'active',   'ken',  '2026-06-15 14:45:00+00');
