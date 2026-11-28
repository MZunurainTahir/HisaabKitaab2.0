-- HisaabKitab schema (SQLite). Money is stored as INTEGER paisa (1 PKR = 100 paisa).
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    username      TEXT    NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT    NOT NULL,
    created_at    INTEGER NOT NULL
);

-- One trip (ledger) per user; the owner is the only person who can read or change it.
CREATE TABLE IF NOT EXISTS trips (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      INTEGER NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
    title        TEXT    NOT NULL,
    budget_paisa INTEGER NOT NULL DEFAULT 0 CHECK (budget_paisa >= 0)
);

CREATE TABLE IF NOT EXISTS members (
    id      INTEGER PRIMARY KEY AUTOINCREMENT,
    trip_id INTEGER NOT NULL REFERENCES trips(id) ON DELETE CASCADE,
    name    TEXT    NOT NULL COLLATE NOCASE,
    UNIQUE (trip_id, name)
);

CREATE TABLE IF NOT EXISTS expenses (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    trip_id        INTEGER NOT NULL REFERENCES trips(id) ON DELETE CASCADE,
    description    TEXT    NOT NULL,
    amount_paisa   INTEGER NOT NULL CHECK (amount_paisa > 0),
    currency       TEXT    NOT NULL DEFAULT 'PKR',
    original_paisa INTEGER NOT NULL,
    payer_id       INTEGER NOT NULL REFERENCES members(id),
    expense_date   TEXT    NOT NULL,
    category       TEXT    NOT NULL,
    split_mode     TEXT    NOT NULL CHECK (split_mode IN ('equal','exact','percent','shares')),
    kind           TEXT    NOT NULL DEFAULT 'expense' CHECK (kind IN ('expense','settlement')),
    note           TEXT    NOT NULL DEFAULT '',
    edited         INTEGER NOT NULL DEFAULT 0,
    deleted_at     INTEGER,                 -- soft delete so the Undo toast can restore a row
    created_at     INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_expenses_trip ON expenses(trip_id, deleted_at);

CREATE TABLE IF NOT EXISTS expense_shares (
    expense_id  INTEGER NOT NULL REFERENCES expenses(id) ON DELETE CASCADE,
    member_id   INTEGER NOT NULL REFERENCES members(id),
    share_paisa INTEGER NOT NULL CHECK (share_paisa >= 0),
    PRIMARY KEY (expense_id, member_id)
);

CREATE TABLE IF NOT EXISTS activity_log (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    trip_id    INTEGER NOT NULL REFERENCES trips(id) ON DELETE CASCADE,
    message    TEXT    NOT NULL,
    created_at INTEGER NOT NULL
);
