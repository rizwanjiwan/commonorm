# Shared commonpub application configuration. Values are literal strings; do not quote them.
# Keep the active config file local. Commit config.example with safe example values.
ENV=dev

# Generated PHP and editable standard Doctrine XML paths are relative to the project root.
COMMONORM_NAMESPACE=<namespace>
COMMONORM_SOURCE_DIR=src/Database
COMMONORM_MAPPING_DIR=schema
COMMONORM_MIGRATION_DIR=migrations
COMMONORM_FIXTURE_DIR=fixtures

# SQLite is the default for a new project. A relative DB_PATH resolves from the project root.
# For MySQL set DB_DRIVER=pdo_mysql and fill in the commonpub DB_* settings below.
DB_DRIVER=pdo_sqlite
DB_PATH=var/database.sqlite
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=app
DB_LOGIN=app
DB_PASSWORD=
DB_CHARSET=utf8mb4

# Optional MySQL SSL files. Leave blank for an ordinary local connection.
# Relative paths resolve from the application root; PDO reads files only when connecting.
DB_SSL_CA=
DB_SSL_CERT=
DB_SSL_KEY=
DB_SSL_VERIFY_SERVER_CERT=true

# Commonpub resolves these paths from its installed classes directory. init calculates them.
LOG_LEV=INFO
LOG_FILE=<log-file>
TMP_DIR=<tmp-directory>
