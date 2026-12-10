# commonorm

Generate a Propel-style PHP API backed by Doctrine ORM. Keep explicit getters, setters, filters, ordering methods, constants, and base/concrete class pairs. Use **standard Doctrine XML** as the editable mapping source.

Requires **PHP 8.5+**. Implements **MySQL and SQLite**. The package is currently a local development package; it has not been published to Packagist.

## Install in a consuming project

Until the package is published, add a Composer path repository pointing to your checkout. Commonpub's current code is on `main`; its older `3.0.4` tag does not contain the current implementation. Declare its VCS repository and development version in the consuming project's root Composer file:

```sh
composer config repositories.commonpub vcs https://github.com/rizwanjiwan/commonpub.git
composer config repositories.commonorm path ../commonorm
composer require 'rizwanjiwan/commonpub:dev-main' 'rizwanjiwan/commonorm:@dev'
vendor/bin/commonorm init --namespace='App\Database'
```

Run these commands from your application's root. `init` creates a shared commonpub `config` file, a safe `config.example`, and the source/mapping/migration/fixture directories. It appends missing settings to an existing config while preserving its original bytes and values. Keep `config`, `logs/`, `tmp/`, and `var/` out of Git; commit `config.example` with safe values. Composer repositories and development-version permissions do not propagate from library dependencies, so both root declarations above are required. Keep the consuming project's lock file.

The new-project default uses SQLite at `var/database.sqlite`. For MySQL, edit the same commonpub file:

```ini
DB_DRIVER=pdo_mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=application
DB_LOGIN=application_user
DB_PASSWORD=local_secret
```

Values are literal strings without quotes. Commonpub owns configuration loading, application logging, and the temporary-directory setting. `CONFIG_ENV=true` enables environment-only configuration when the file is absent; a present file wins. See the [configuration guide](docs/CONFIGURATION.md) for all settings, path rules, logging, caching, and existing-project upgrades.

## Start a new model

```sh
vendor/bin/commonorm model:create User --table=users
```

Edit `schema/App.Database.entities.User.dcm.xml`. The file uses Doctrine's own XML namespace and is validated against the XSD shipped with your installed Doctrine ORM:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">
  <entity name="App\Database\entities\User"
          table="users"
          repository-class="App\Database\repositories\UserRepository">
    <id name="id" column="id" type="integer">
      <generator strategy="IDENTITY"/>
    </id>
    <field name="name" column="name" type="string" length="120" nullable="false"/>
    <field name="email" column="email" type="string" length="254" nullable="false"/>
  </entity>
</doctrine-mapping>
```

Then generate the PHP API:

```sh
vendor/bin/commonorm build
vendor/bin/commonorm build --check
```

`--check` writes nothing and exits with a failure code if output is missing or stale. Generation does not open a database. It validates the whole mapping catalog, relationships, PHP syntax, and existing base-file ownership before writing generated files.

Build also generates `src/Database/commonorm-mappings.json` (under your configured source directory).
Commit it with the generated PHP and deploy both with the matching XML and locked dependencies.
Production reads this summary without hashing mappings on every request; `dev`/`test` still validate
XML directly. Run `build --check` before deployment. Migration and schema create/update/validate commands
reject a present stale summary. See [runtime caching and deployment](docs/RUNTIME-CACHE.md).

## Generated and editable files

| Location under `src/Database` | Ownership |
| --- | --- |
| `commonorm-mappings.json` | Generated portable mapping summary; track with generated PHP |
| `entities/base/UserBase.php` | Generated fields, accessors, column/enum constants, typed repository lookup |
| `entities/User.php` | Created once; application/domain behavior |
| `query/base/UserQueryBase.php` | Generated named filters, ordering, relationship joins |
| `query/child/UserChildQuery.php` | Generated related-record scope extending the concrete query; adds mode selection and `end()` |
| `query/related/UserRelatedQuery.php` | Generated owning scope with EXISTS/NOT EXISTS/INNER/LEFT modes and `end()` |
| `query/aggregate/UserAggregateQuery.php` | Generated scalar grouping, aggregate, HAVING, and report-ordering methods |
| `query/UserQuery.php` | Created once; application searches composed from base methods |
| `repositories/base/UserRepositoryBase.php` | Generated concrete query entry point and supported key handling |
| `repositories/UserRepository.php` | Created once; application persistence operations |
| `Comparison.php`, `SortDirection.php`, `JoinType.php` | Generated project enums |
| `types/TypeRegistry.php` | Generated schema-owned enum registrations |
| `EntityManagerFactoryBase.php` | Generated bootstrap base extending the shared package implementation |
| `EntityManagerFactory.php` | Created once; application bootstrap customization |

Runtime implementations stay in the installed package. Project classes contain the explicit model API and generated registrations. Rebuilding replaces marked generated files and preserves all concrete classes. Existing unmarked files at generated destinations are rejected. Renaming/removing models also requires reviewing old concrete classes and removing obsolete generated files; the generator does not delete application files.

Generated scalar relationship setters use `Scope::reference()`: ordinary identifiers stay lazy; association-based identifiers use Doctrine `find()` to preserve typed associations. Consumers that call `EntityManager::getReference()` directly for those targets must also update their callers. See [reference behavior and consumer upgrade steps](docs/REFERENCES.md) for queries, missing rows, and deeper-identifier limits.

Mapped properties live on non-abstract generated bases. Standard XML maps the **concrete entity** and its inherited properties. There is no second generated XML source or duplicated attribute mapping.

## Application bootstrap and queries

```php
use App\Database\Comparison;
use App\Database\SortDirection;
use App\Database\entities\User;
use App\Database\query\UserQuery;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\Scope;

require __DIR__.'/vendor/autoload.php';
$project = new Project(__DIR__);
$manager = $project->getDefaultManager();

$user = (new User())->setName('Ada')->setEmail('ada@example.test');
User::getRepository($manager)->save($user);

$page = UserQuery::create($manager)
    ->filterByName('%Ada%', Comparison::LIKE)
    ->orderById(SortDirection::DESC)
    ->paginate(1, 25);

foreach ($page->getResults() as $result) {
    echo $result->getName();
}

Scope::reset();
```

`Project` registers the configured source namespace with Composer's existing loader. Also add the matching PSR-4 entry to your application's `composer.json` for IDE discovery and direct model access before bootstrap. With the defaults, `"App\\": "src/"` covers `App\Database`.

`Project::getDefaultManager()` binds its cached default to static query scope on every lookup. Explicit manager arguments remain useful in tests, transactions, and workers. Use `$project->beginJob()` at each new job boundary to discard the previous identity map while retaining its connection and active caller transaction. `createManager($ownedConnection)` creates an independent manager; `$project->useManager($manager)` replaces both the project's default and static scope. `Scope::useManager()` alone changes only static scope. See [manager lifecycle](docs/QUERIES.md#manager-lifecycle) for reset and failed-flush recovery. Writes are never retried automatically.

Queries build Doctrine expressions as methods are chained. Available comparisons are equality/inequality, greater/less comparisons, `LIKE`, `NOT_LIKE`, `IN`, `NOT_IN`, `ISNULL`, and `ISNOTNULL`. Empty `IN` matches no rows; empty `NOT_IN` adds a true condition. Bindings are parameterized. Scalar/list mismatches are rejected. `exists()` uses one scalar SELECT without loading entities. `findOne()`, `exists()`, `count()`, and `paginate()` do not leave limits on the original query. Pages contain typed results, total count, current page, last page, and `getLinks()` navigation. Strict pagination is the default; opt into `PaginationMode::PROPEL` for existing endpoints that use page zero, negative pages, or last-page clamping. Use `distinct()` or `withCollectionPagination()` when custom joins multiply rows per root.

Chained filters combine with AND. Concrete query methods can combine generated filters in protected named OR groups, expressing searches such as `active AND (name matches OR email matches)`. Named groups are replaceable and cannot be opened inside each other. For compound predicates such as `(A AND B) OR (C AND D)`, use Doctrine's expression builder with protected `bindValue()` and `appendCondition()`. These conditions and their bindings participate in normal chaining, replacement, and cloning. Specialized single comparisons can use protected `addFilter()`. Native SQL belongs in a concrete repository using its existing manager connection; there is no `whereSql()` API. Direct builder WHERE changes can be discarded by later generated filters.

Read the [query guide](docs/QUERIES.md) for complete examples of AND/OR composition, all comparisons, custom DQL/SQL, joins, ordering, result methods, pagination, limits, and cloning.

For reports, apply entity filters before `aggregate()`, then use generated methods such as
`groupByCustomerId()`, `sumAmountCents('totalPaidCents')`, and `havingSumAmountCents()`.
`findAs(CustomerPaymentSummary::class)` executes one narrow scalar SELECT and returns typed
application report objects without loading entities. Exact-input SUM/AVG results are numeric
strings; empty-input and nullable-column results require nullable DTO parameters. See the
[aggregate guide](docs/AGGREGATES.md) for the example schema, handwritten CommonORM example,
result types, supported joins, and MySQL/SQLite precision limits. Rebuild generated bases and
`query/aggregate/` after upgrading; concrete classes are preserved.

For large results, `iterate()` hydrates one SELECT incrementally; `batches(500)` reads
bounded keyset windows without COUNT or OFFSET. Both preserve complete query predicates
and leave manager cleanup explicit. See [iteration and its limits](docs/QUERIES.md#large-result-iteration).
For CSV reports, the [bounded export guide](docs/QUERIES.md#bounded-csv-exports)
and its [tested application example](docs/examples/export-report-rows.php) show
authorized integer-ID batches, related lookups, immediate row writes, and owned
resource cleanup. They also describe concurrency and buffering limits, and the
application measurements needed to establish actual memory and query savings.

Related-record searches use generated child scopes: when `Communication` maps a `file` association,
`$files->useCommunicationQuery()->asExists()->filterByType($type)->end()` adds one complete EXISTS
predicate to the retained file query. Use `asNotExists()` with the same universal `end()` for
absence. All child filters apply to one row, and matching children do not duplicate parents or
require inverse collections. The generated child subtype extends the concrete application query;
related-only methods stay off ordinary queries. See [related predicates](docs/QUERIES.md#related-record-exists-and-not-exists)
for typed return values, alias-aware custom methods, OR groups, and regeneration requirements.

Owning relationships use the same scope pattern: `$tasks->useOwnerQuery()->asExists()`
filters by a matching owner, while `asInnerJoin(fetch: true)` also loads it for display.
Use `asLeftJoin(fetch: true)` to retain roots with missing related rows. These scopes can
nest through paths such as owner/team, inherit concrete target query methods, and close
with `end(): void`. Choose owning modes before filters. See [relationship scopes](docs/RELATIONSHIPS.md)
for examples, aliases, ON conditions, fetch rules, and upgrade naming requirements.

Repository instances come from Doctrine's existing repository cache. `EntityInterface` requires static `getRepository()`; generated entities supply a concrete repository return type. Entities do not carry a manager and have no instance `save()` or `delete()`. Query `delete()` removes matching entities through Doctrine and flushes once, returning the selected model count. Repository and query flushes also flush other pending changes in that manager's unit of work, following normal Doctrine behavior.

Generated repository `findPks($ids)` returns a typed batch lookup with explicit
requested, found, and missing membership. Repeated result reads execute no SQL;
an unrequested key raises `InvalidArgumentException` instead of looking like a
known miss. Requests deduplicate in first-request order and select at most 900
keys per chunk, with a possible additional bounded collation check for text.
Managed objects are reused; later inserts require a new lookup. See
[batch primary-key lookups](docs/QUERIES.md#batch-primary-key-lookups) for key
normalization, supported shapes, collations, and request/job lifetime.

Generated owning relationships also provide child batches such as
`Payment::getRepository($manager)->findBySaleIds($saleIds)`. The typed
`ChildLookup<TKey, Payment>` returns a complete ordered list for each requested
key, including `[]` for no matching children, and rejects unrequested keys.
Fetch independent child types separately in bounded owner-key chunks. Result
reads execute no SQL and do not initialize parent collections. See
[batch child lookups](docs/QUERIES.md#batch-child-lookups) for identity rules,
ordering, known empties, filters, and collection boundaries.

For bounded cleanup that can bypass ORM removal behavior, `deleteBulk()` selects complete scalar identifiers and deletes them together. It requires an explicit limit and an empty manager by default, preserves caller transactions, and never flushes or clears managed work. ORM events, removal cascades, and implicit version checks are bypassed; database constraints remain active. See [bulk deletion](docs/QUERIES.md#bounded-bulk-deletion) for supported keys/joins, parameter chunking, and the explicit stale-state option.

## One CLI

Run `vendor/bin/commonorm list` or add `--help` to any command. This is Symfony Console containing native Doctrine commands plus package commands:

| Command | Purpose |
| --- | --- |
| `init` | Create/complete shared commonpub configuration without overwriting existing values |
| `model:create User` | Start an editable standard XML mapping |
| `build [--check]` | Generate/check the typed PHP API |
| `propel:import schema.xml` | Import known Propel schema features without loading Propel |
| `propel:baseline 'Namespace\Version...'` | Compare the existing schema and record a reviewed initial version |
| `orm:info`, `orm:mapping:describe` | Native Doctrine mapping inspection |
| `orm:validate-schema` | Native mapping validation plus the shared physical schema comparison |
| `orm:schema-tool:create [--dump-sql]` | Create a new database's mapped tables |
| `orm:schema-tool:update --dump-sql` | Preview changes to mapped tables |
| `migrations:diff` | Native SQL migration generation using the common schema provider |
| `migrations:generate` | Native blank SQL migration scaffold |
| `migrations:generate-data` | PHP data migration scaffold with dry-run protection |
| `migrations:migrate [--dry-run]` | Native ordered migration execution and version history |
| `fixtures:create ExampleFixture` | Standard Doctrine fixture scaffold |
| `fixtures:load [--purge]` | Native dependency-ordered fixture execution; append by default |

ORM schema create/update/validate extend Doctrine's commands to use the same schema as migration diffs. Other Doctrine commands remain upstream implementations. Unmapped tables and retained Propel migration history are excluded from managed-table diffs. Diff generation also protects Doctrine's own history table.

## Schema and data migrations

For a new database, review and apply the generated initial migration:

```sh
vendor/bin/commonorm migrations:diff --from-empty-schema
vendor/bin/commonorm migrations:migrate --dry-run
vendor/bin/commonorm migrations:migrate
```

For subsequent changes, edit XML, run `build`, generate `migrations:diff`, review its SQL, and execute it. Use migrations for deployed databases; schema-tool creation is useful for disposable test databases.

For PHP data changes, generate `migrations:generate-data` and implement its typed `migrateUp(EntityManagerInterface $manager)` method. These versions share Doctrine's connection, transaction, ordering, and history. Their PHP write method is skipped during dry runs. A failed transactional data change rolls back without recording its version. Separate SQL schema changes from subsequent PHP data changes. See [migration instructions](docs/MIGRATING-FROM-PROPEL.md).

## Database behavior and current scope

MySQL preserves unsigned types, original column lengths/defaults, table engine/charset/collation, named indexes, FULLTEXT indexes, ordinary/string/derived/composite keys, and original ordinal enum storage. The full example schema is retained as a test fixture: **60 tables, 548 columns, 72 enum columns, 51 foreign keys, 123 explicit indexes, and 3 unique constraints**.

SQLite qualifies index names because they must be unique across its database. A MySQL FULLTEXT index becomes an ordinary SQLite index, with a reported notice. For a composite ORM identifier with one generated integer component, SQLite uses that component as `INTEGER PRIMARY KEY AUTOINCREMENT` and retains a unique index on the complete identifier. `INTEGER PRIMARY KEY` supplies ID generation; `AUTOINCREMENT` additionally prevents automatic reuse of previously committed IDs after deletion. Generated repositories save without preassigned fixture IDs on both SQLite and MySQL. See [generated composite identifiers](docs/SCHEMA.md#generated-composite-identifiers) for legacy tables, reviewed upgrades, and transaction behavior. SQLite cannot reproduce MySQL unsigned ranges or collation behavior. MySQL tests cover the native definitions.

The initial generator supports scalar fields and owning single-column many-to-one/one-to-one relationships, including derived identifiers. It rejects generation of inverse/to-many relationships, entity inheritance, embeddables, native PHP enum classes, composite foreign keys, and unsupported field types. There is no claim to implement every Doctrine or Propel feature. The importer rejects unknown Propel elements/attributes rather than silently discarding them. See [schema details](docs/SCHEMA.md).

SQL migrations target the selected database platform. A MySQL SQL migration is not automatically a SQLite migration. Platform-specific schema handling has an explicit extension contract; PostgreSQL support has not been implemented.

## Develop and verify this package

```sh
composer install
composer test -- --exclude-group mysql
```

To run the complete suite with an isolated MySQL service and PHP 8.5:

```sh
docker compose run --build --rm php
docker compose down --volumes
```

MySQL tests create/drop only uniquely named `commonorm_test_...` databases. They require explicit `COMMONORM_MYSQL_TESTS=1` and test connection variables. The Compose environment generates disposable TLS certificates and tests a separate account requiring a client certificate; no application certificate files are mounted. Remove its test volumes after use to discard those short-lived keys. Tests own their schemas and data; no application runtime or database is required. The Composer lock file makes package-development dependencies reproducible.

Read [configuration](docs/CONFIGURATION.md), [queries](docs/QUERIES.md), [architecture](docs/ARCHITECTURE.md), [standard XML examples](docs/SCHEMA.md), [Propel migration steps](docs/MIGRATING-FROM-PROPEL.md), and the reusable [AI integration guide](docs/AI-INTEGRATION.md).

The package currently uses a proprietary license designation. No public distribution license has been assigned.
