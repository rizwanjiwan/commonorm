-- Independent snapshot of the former package layout. IDs had to be assigned explicitly.
CREATE TABLE audit_records (
    id INTEGER NOT NULL,
    file_id INTEGER NOT NULL,
    details VARCHAR(120) NOT NULL,
    created DATETIME NOT NULL,
    PRIMARY KEY (id, file_id)
)
