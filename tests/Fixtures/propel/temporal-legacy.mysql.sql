-- Frozen mixed-storage legacy shapes. These declarations are not generator output.
-- Nullable DATETIME and required DATETIME without defaults reproduce the supplied
-- historical definitions using generic names. TIMESTAMP cases guard mixed storage.
CREATE TABLE temporal_records (
    id VARCHAR(32) NOT NULL,
    optional_datetime DATETIME DEFAULT NULL,
    plain_datetime DATETIME,
    required_datetime DATETIME NOT NULL,
    optional_timestamp TIMESTAMP NULL DEFAULT NULL,
    required_timestamp TIMESTAMP NOT NULL,
    default_timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    default_datetime DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fixed_datetime DATETIME NOT NULL DEFAULT '2020-01-02 03:04:05',
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
