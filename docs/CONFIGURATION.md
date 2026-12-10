# Shared configuration with commonpub

Commonorm uses [commonpub](https://github.com/rizwanjiwan/commonpub) for application settings, logging, and temporary paths. Keep database and commonorm settings in the application's shared root `config` file. `Configuration` converts those strings into validated paths and native Doctrine DBAL parameters. It is a typed snapshot, not another configuration store.

## Initialize or complete settings

Run from the consuming application's root:

```sh
vendor/bin/commonorm init --namespace='App\Database'
```

For a new project this creates `config`, `config.example`, `src/Database/`, `schema/`, `migrations/`, `fixtures/`, `var/`, `logs/`, and `tmp/`. It does not open a database or initialize commonpub's logger. `config.example` contains safe defaults; review it before committing. Ignore the active `config`, `logs/`, `tmp/`, and `var/` in the consuming project's Git configuration.

For an existing file, init appends missing keys. It preserves existing bytes, credentials, empty values, custom directories, logging choices, and unrelated settings. An existing `config.example` is preserved. Repeated initialization with no missing keys makes no changes. The namespace option supplies a default only; it does not replace an existing `COMMONORM_NAMESPACE`.

Commonpub reads literal `KEY=value` lines, ignores blank lines and comments beginning with `#`, trims surrounding whitespace, and splits at the first `=`. Write namespace backslashes directly. Do not quote values or use `${...}` interpolation. Quotes would become part of the value. Empty passwords and a password of `0` are preserved.

```ini
ENV=dev
COMMONORM_NAMESPACE=App\Database
COMMONORM_SOURCE_DIR=src/Database
COMMONORM_MAPPING_DIR=schema
COMMONORM_MIGRATION_DIR=migrations
COMMONORM_FIXTURE_DIR=fixtures
DB_DRIVER=pdo_sqlite
DB_PATH=var/database.sqlite
```

## Supported settings

| Key | New-project value or behavior |
| --- | --- |
| `COMMONORM_NAMESPACE` | `App\Database`; valid PHP namespace for generated classes |
| `COMMONORM_SOURCE_DIR` | `src/Database`; generated PHP and preserved concrete classes |
| `COMMONORM_MAPPING_DIR` | `schema`; editable standard Doctrine XML |
| `COMMONORM_MIGRATION_DIR` | `migrations`; native SQL and PHP data migrations |
| `COMMONORM_FIXTURE_DIR` | `fixtures`; standard Doctrine fixtures |
| `DB_DRIVER` | `pdo_sqlite`; also supports `pdo_mysql` |
| `DB_PATH` | `var/database.sqlite`; SQLite file, absolute file, or `:memory:` |
| `DB_HOST` | `127.0.0.1`; MySQL server |
| `DB_PORT` | `3306`; integer from 1 to 65535 |
| `DB_DATABASE` | `app`; MySQL database |
| `DB_LOGIN` | `app`; commonpub's existing username key |
| `DB_PASSWORD` | Empty string; MySQL password |
| `DB_CHARSET` | `utf8mb4`; MySQL connection charset |
| `DB_SSL_CA` | Empty; optional MySQL certificate authority file |
| `DB_SSL_CERT` | Empty; optional MySQL client certificate file |
| `DB_SSL_KEY` | Empty; optional MySQL client private key file |
| `DB_SSL_VERIFY_SERVER_CERT` | `true`; accepts `true` or `false`, ignoring case |
| `ENV` | Init writes `dev`; absent means `prod`. `dev`/`test` select memory metadata caching |
| `LOG_LEV` | `INFO`; commonpub's logger level |
| `LOG_FILE` | Init computes a suffix resolving to this application's `logs/commonorm.log` |
| `TMP_DIR` | Init computes a suffix resolving to this application's `tmp/` |

The four commonorm output directories must be nonempty paths beneath the project root, without traversal. A relative SQLite `DB_PATH` resolves from that same root. Create a custom SQLite file's parent directory before opening it; init creates `var/` for its default path.

For an older commonpub MySQL application, `DB_DATABASE` without `DB_DRIVER` implies `pdo_mysql`. Init preserves this by adding `DB_DRIVER=pdo_mysql`. Without either key, the runtime default is SQLite. An explicit `DB_DRIVER` always wins. Database credentials stay in DBAL's standard connection configuration boundary; model code uses named generated methods.

## MySQL SSL connections

Set the paths in the application's shared `config`, or in its environment-only configuration:

```ini
DB_SSL_CA=certificates/mysql/ca-cert.pem
DB_SSL_CERT=certificates/mysql/client-cert.pem
DB_SSL_KEY=certificates/mysql/client-key.pem
DB_SSL_VERIFY_SERVER_CERT=true
```

These are ordinary file paths. Relative paths resolve from the application root;
absolute paths are preserved. They do not use commonpub's logging path-suffix convention.
Files must be readable by the PHP process on the machine opening the connection.
Configuration loading, `init`, and `build` do not open or require certificate files.
Certificates that exist only on production do not need to be present on a developer's machine.

Any nonempty SSL file setting adds the corresponding native PDO MySQL `driverOptions`.
The default project bootstrap and all CommonORM CLI commands share these settings,
including schema validation and migration baselining. Blank paths add no SSL options,
so existing local connections keep their previous behavior. Init writes blank paths
and enables server verification by default; it does not activate SSL by itself.

Server certificate verification defaults to `true`. An existing application that
explicitly disabled verification can retain that choice with
`DB_SSL_VERIFY_SERVER_CERT=false`. Setting that flag alone does not enable SSL.
Invalid boolean values are rejected. Configured SSL requires PHP's `pdo_mysql`
extension. PDO connection failures propagate; CommonORM does not retry without SSL.

To verify the actual connection, inspect `SHOW SESSION STATUS LIKE 'Ssl_cipher'`
and `SHOW SESSION STATUS LIKE 'Ssl_version'` on that same connection. Expect a
nonempty cipher and a TLS version. A successful mapping check alone does not prove
that a connection used SSL. Explicitly injected DBAL connection arrays remain
caller-owned and may supply their own native `driverOptions`.

## File and environment precedence

Commonpub initializes once per PHP process. If the application already called `Config::init()`, commonorm reuses those settings. Load the desired application config before creating the first project snapshot. Later changes require a new process or a deliberately created explicit snapshot.

For environment-only operation, set `CONFIG_ENV=true` and omit the root config file. Commonpub then reads environment variables. A present file takes precedence even when `CONFIG_ENV=true`; file settings are not merged with environment overrides. Commonorm does not read `.env` or add another environment loader.

In environment-only mode, init creates its example and configured directories without creating an active config file. Missing config with environment-only mode disabled produces commonpub's `FileNotExistException`. CLI `list` and `help` work without configuration or generated classes.

## Logging and path conventions

Normal `Project` loading obtains a named `Commonorm` logger from commonpub's `LogManager`. Its configured handlers and level remain authoritative. The usual file handler rotates dated log files. Existing commonpub database logging settings are honored; that optional handler may open its own logging connection. Init explicitly uses a silent logger so it can complete configuration without contacting that service. Build does not open the ORM database.

Commonpub resolves `LOG_FILE` and `TMP_DIR` by appending their values to its installed `src/classes` directory. These values are **path suffixes**, not ordinary absolute paths or paths relative to the application root. Init calculates them from the actual installed location, including Composer symlink installs. Existing values are preserved. If deployment changes the relative layout between commonpub and the application, review these paths before use. `Config::getTmpDir()` is the authoritative resolved temporary directory.

For application tooling that needs to calculate a suffix, use the same conversion after loading Composer:

```php
use rizwanjiwan\commonorm\Configuration;

$logSuffix = Configuration::commonPath(__DIR__.'/logs/application.log');
$temporarySuffix = Configuration::commonPath(__DIR__.'/tmp');
```

Put those strings into the shared settings or the application's established commonpub initialization. Missing `LOG_FILE`, `LOG_LEV`, and `TMP_DIR` receive nonpersistent project defaults during runtime loading; existing values remain untouched. Do not enable extra stdout logging in SQL/JSON-producing CLI commands.

In `ENV=dev` and `ENV=test`, Doctrine uses Symfony's `ArrayAdapter` for process-local metadata caching. Other environments use `PhpFilesAdapter` under `Config::getTmpDir()/commonorm-cache`. The cache namespace includes the project and XML content hashes so changed mappings use new metadata. Symfony remains the cache implementation; commonpub supplies the shared settings and temporary root.

Build generates `commonorm-mappings.json` under `COMMONORM_SOURCE_DIR`. Track this portable mapping fingerprint, enum definitions, and owned-table summary with generated PHP. Production reads a compatible artifact directly without hashing XML; deploy it with matching mappings/classes/dependencies and run `build --check` before deployment. Migration and schema create/update/validate commands reject present stale artifacts without rewriting them. There is no new configuration key. Projects without a compatible artifact retain Symfony's content-hashed runtime summary cache. Development/test environments ignore the artifact and validate directly. See [runtime cache behavior and deployment](RUNTIME-CACHE.md).

## Explicit configuration for embedding and tests

Applications that already own typed connection settings or a test logger may inject them directly. This does not initialize commonpub's global configuration or logger:

```php
use Psr\Log\NullLogger;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Runtime\Project;

$settings = new Configuration(
    root: __DIR__,
    namespace: 'App\\Database',
    connection: ['driver' => 'pdo_sqlite', 'path' => ':memory:'],
    logger: new NullLogger(),
    temporaryDirectory: __DIR__.'/tmp',
    environment: 'test'
);
$project = new Project(__DIR__, $settings);
```

Direct construction defaults to a silent PSR logger and production metadata caching. To load shared settings with an explicitly owned logger, use `Configuration::fromCommonConfig($root, $logger)`. Ordinary runtime code can obtain the existing snapshot and logger through `$project->configuration()`.

## Upgrade an earlier commonorm scaffold

1. Inspect its existing `commonorm.php` and directory settings. Preserve any custom connection, logger, and factory behavior deliberately.
2. If mappings are under `config/doctrine/`, move them to `schema/` or another chosen mapping directory. Preserve other files in `config/` deliberately. The root path `config` must become a file; init refuses to overwrite an existing directory.
3. Run init and transfer the old settings into shared commonpub keys. Use `DB_LOGIN`, not the former scaffold's `DB_USER`. Put custom runtime behavior in the application's bootstrap or concrete entity-manager factory. Explicit `Configuration` injection remains available when needed.
4. Remove the obsolete `commonorm.php` bootstrap after transferring its behavior. Commonorm no longer loads it. There is no fallback between the two configuration formats.
5. Review `config.example` and ignores, run `build --check`, and validate against an owned test database before application use.

## Dependency installation

The package currently requires commonpub `dev-main`. The package-development lock records revision `2f896f2c9e1e26be75952586a29e6b19d8f68e6a`. Its older `3.0.4` tag is not the same source as current main, even though current commonpub's manifest still declares that version. Until a suitable tagged release exists, consumers must declare the VCS repository and allow `dev-main` explicitly as shown in the README. Their own lock file records the selected revision.

Commonpub brings its existing dependency set, including libraries for web views, email, OAuth, queues, and telemetry. Commonorm uses its configuration and logging services without initializing those unrelated services. Composer's optional discovery plugins are disabled in this package's development manifest. Consumers retain their own plugin policy; this integration does not require those plugins to be enabled.
