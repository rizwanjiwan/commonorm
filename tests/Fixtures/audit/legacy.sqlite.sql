-- Independent legacy DDL deliberately lacks commonorm's composite unique index.
-- SQLite still generates id because it is the single INTEGER PRIMARY KEY.
CREATE TABLE audit_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    file_id INTEGER NOT NULL,
    details VARCHAR(120) NOT NULL,
    created DATETIME NOT NULL
)
