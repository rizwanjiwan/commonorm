# commonorm cheat sheet

Run these commands from the **consuming application's root**, with PHP 8.5+ and
commonorm installed through Composer. Examples use the default `App\Database`
namespace and directories. Adjust paths and class names for your configuration.
For installation, see [README.md](README.md#install-in-a-consuming-project).

**Everyday sequence:** edit XML → `build` → `migrations:diff` → review the migration
→ `migrations:migrate --dry-run` → `migrations:migrate`.

## 1. Create and build a model

### 1.1 Initialize once per application

```sh
vendor/bin/commonorm init --namespace='App\Database'
```

Check the shared commonpub `config` file before running database commands. New
projects default to SQLite at `var/database.sqlite`. For MySQL, configure the
`DB_DRIVER`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_LOGIN`, and `DB_PASSWORD`
settings. Keep credentials out of Git. See [configuration](docs/CONFIGURATION.md).

### 1.2 Create the editable XML mapping

```sh
vendor/bin/commonorm model:create User --table=users
```

This creates `schema/App.Database.entities.User.dcm.xml` with an integer primary
key. Edit it to add fields, for example:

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

### 1.3 Generate and check the PHP classes

```sh
vendor/bin/commonorm build
vendor/bin/commonorm build --check
```

`build` generates the entity, query, and repository API without opening a database.
`build --check` writes nothing and exits unsuccessfully if generated output is
missing or stale. Neither command creates database tables; use section 2 next.

| Default path | How to use it |
| --- | --- |
| `schema/*.dcm.xml` | Edit fields, relationships, and physical schema definitions here. |
| `src/Database/entities/base/UserBase.php` | Generated properties, getters, setters, and constants; rebuilt by `build`. |
| `src/Database/query/base/UserQueryBase.php` | Generated typed filters and ordering methods; rebuilt by `build`. |
| `src/Database/query/aggregate/UserAggregateQuery.php` | Generated aggregate reports; rebuilt by `build`. |
| `src/Database/query/related/UserRelatedQuery.php` | Generated owning relationship modes; rebuilt by `build`. |
| `src/Database/repositories/base/UserRepositoryBase.php` | Generated persistence/query entry points; rebuilt by `build`. |
| `src/Database/entities/User.php` | Created once; add application behavior here. |
| `src/Database/query/UserQuery.php` | Created once; add application searches here. |
| `src/Database/repositories/UserRepository.php` | Created once; add application persistence operations here. |

Rebuilds preserve concrete classes. Renaming or removing a model requires reviewing
obsolete files yourself; generation does not delete application files. Add the
matching Composer PSR-4 mapping for IDE discovery, such as `"App\\": "src/"`,
then run `composer dump-autoload`.

### 1.4 Use the model after applying its migration

```php
<?php

declare(strict_types=1);

use App\Database\entities\User;
use App\Database\query\UserQuery;
use rizwanjiwan\commonorm\Runtime\Project;

require __DIR__.'/vendor/autoload.php';

// Bootstrap from the application root and use its configured database manager.
$project = new Project(__DIR__);
$manager = $project->getDefaultManager();

$user = (new User())->setName('Ada')->setEmail('ada@example.test');
User::getRepository($manager)->save($user);

$savedUser = UserQuery::create($manager)->filterByEmail('ada@example.test')->findOne();
```

Entities use repositories for saving and deleting. For more filters, ordering,
pagination, and worker manager lifecycle, see [queries](docs/QUERIES.md).

For a plain primary-key lookup, use the generated repository method:

```php
$repository = User::getRepository($manager);
$byId = $repository->findPk($user->getId()); // User|null; reuses this manager's saved object.
```

`findPk()` delegates to Doctrine's `find()`. Its parameter is the mapped key's PHP
type: integer keys use `int`, string/GUID keys use `string`, and BIGINT uses
`int|string` without truncating numeric strings. Single derived keys accept the
root scalar type. Missing rows return `null`; repeated managed lookups need no
additional SQL and retain unflushed values. The method does not flush or refresh.

Keep authorization, tenant, state, and date restrictions in filtered queries.
Composite models have no `findPk()`; supply the complete key to inherited `find()`
or filter every key component. After upgrading the package, run `build` and
`build --check` to refresh bases while preserving concrete files. See
[primary-key lookups](docs/QUERIES.md#look-up-a-primary-key) for the full behavior.

For repeated key resolution, retain one completed batch result within the request
or job. Assuming IDs 10 and 30 exist and 20 is absent:

```php
$lookup = $repository->findPks([30, 20, 10, 30]);
$requestedIds = $lookup->getRequestedIds(); // [30, 20, 10]
$users = $lookup->getResults();             // [User for 30, User for 10]
$missingIds = $lookup->getMissingIds();     // [20]
$user = $lookup->get(30);                   // User
$missing = $lookup->get(20);                // null
// $lookup->get(40) throws InvalidArgumentException because 40 was not requested.
```

Result reads execute no SQL. IDs deduplicate in first-request order. BIGINT accepts
mixed `int|string` inputs and normalizes decimal identity without truncation;
string keys retain their exact bytes and must use their stored spelling. Empty
supported requests execute no SQL. Selection uses chunks of at most 900 keys,
with at most one additional bounded collation check per partially matched text
chunk. Composite/unsupported key batches throw `LogicException`.

Found entities reuse the manager's objects and unflushed values. Batch membership
comes from stored rows; unflushed inserts remain absent. A later insert needs a
new lookup. Discard old results at request/job boundaries. Review handwritten
`findPks()` methods before rebuilding bases. See
[batch lookups](docs/QUERIES.md#batch-primary-key-lookups) for exact types,
collation behavior, SQL counts, and lifetime rules.

For complete child lists across several authorized owners, use the generated
method for the owning association. Assuming `Payment` maps `sale`/`saleId`:

```php
$payments = Payment::getRepository($manager)->findBySaleIds([30, 20, 30]);
$salePayments = $payments->get(30);         // list<Payment>, primary key ascending
$empty = $payments->get(20);               // [] when no matching children exist
$requested = $payments->getRequestedIds(); // [30, 20]
$emptyIds = $payments->getEmptyIds();       // Requested keys with empty lists
// $payments->get(40) throws InvalidArgumentException: never requested.
```

`ChildLookup<TKey, Payment>` records complete lists, including known empties;
an empty list does not establish owner existence. Input types and normalization
follow `findPks()`. Selection uses at most 900 owner keys per chunk plus a
possible bounded collation check; result reads execute no SQL. All child
primary-key components determine ordering. Composite child keys and supported
derived owner keys work; composite owner relationships remain unsupported.

Fetch payments, fields, emails, and phones separately through their own
repositories. The result does not initialize parent collections, flush pending
writes, or create domain defaults. Managed objects retain edits; grouping uses
stored foreign keys. Later database/filter changes need a new batch. Keep
authorization in application queries, rebuild bases, and review conflicting
`findBy...Ids()` methods. See [child batches](docs/QUERIES.md#batch-child-lookups)
for exact types, limits, collations, and collection boundaries.

### Related rows: EXISTS and NOT EXISTS

When `Communication` maps an owning `file` association, query files without joining or loading
their communication collection:

```php
$files = FileQuery::create($manager);
$files->useCommunicationQuery()
    ->asExists() // Use asNotExists() to require no matching communications.
    ->filterByType(Communication::TYPE_EMAIL)
    ->filterByCreated($cutoff, Comparison::LESS_THAN)
    ->end();
$page = $files->orderById()->paginate(1, 10);
```

The example assumes these fields and enum labels exist. All child filters must match one row;
several matching children still produce one parent. Choose a mode explicitly and close the scope
with `end(): void`, then continue using the retained parent. Opening, choosing a mode, and ending
execute no SQL. NOT EXISTS includes parents with no children. A normal nonempty page uses count
plus row selection without collection pagination.

The returned generated `CommunicationChildQuery` extends the concrete `CommunicationQuery`;
related-only methods stay off ordinary queries. Rebuild bases and generated `query/child/` files
after upgrading. Concrete queries must be extendable. Custom methods reused in a child must use
`$this->rootAlias` instead of hardcoding `e`. Child scopes reject terminal reads/writes, limits,
ordering, and fetch selections; execute the completed parent. Multiple associations from the same
child type use explicit names such as `useCommunicationViaSourceFileQuery()`. See
[related-record predicates](docs/QUERIES.md#related-record-exists-and-not-exists) for grouping,
cloning, supported shapes, and migration details.

### 1.5 Check whether a matching row exists

```php
$hasUser = UserQuery::create($manager)->filterByEmail('ada@example.test')->exists();
```

`exists()` runs one scalar SELECT limited to one row. It loads no entities and
does not run `postLoad`. It retains filters, joins, typed bindings, and named
groups. Like `findOne()`, it overrides any existing limit, including `limit(0)`,
on a clone. A concrete query's offset remains effective; collection pagination
counts distinct roots without invoking the entity paginator. The source query
keeps its ordering, offset, and limit. See [result behavior](docs/QUERIES.md#ordering-and-results).

### 1.6 Delete a bounded cleanup batch without loading models

```php
$cleanupManager = $project->createManager($manager->getConnection());
try {
    $removed = UserQuery::create($cleanupManager)
        ->filterByEmail('obsolete@example.test')
        ->orderById()
        ->limit(500)
        ->deleteBulk();
} finally {
    $cleanupManager->close();
}
```

`deleteBulk()` requires a limit and an empty manager by default. It selects complete
scalar identifiers, then deletes them together. A normal 500-row single-key batch
uses one SELECT and one DELETE. Larger key batches are split at 900 identifier
parameters per DELETE. Root ordering and offsets remain effective; missing ID
sort fields are appended ascending. The return counts actual root deletions.

ORM events, removal cascades, and implicit version checks are bypassed; database
constraints still apply. The method preserves caller transactions and never flushes
or clears managed work. Explicit `allowStaleManagedState: true` preserves existing
objects, which can remain stale after deletion. Use `delete()` for ORM removal
behavior. See [supported shapes and transaction rules](docs/QUERIES.md#bounded-bulk-deletion).

### 1.7 Defer writes to an explicit batch boundary

```php
$repository = User::getRepository($manager);
$user = (new User())->setName('Ada')->setEmail('ada@example.test');
$repository->persist($user); // No INSERT or manager flush here.
// Persist the remaining models from this bounded source page.
$manager->flush();          // Writes every pending change on this manager.
$id = $user->getId();        // Ordinary generated IDs are available after flush.
$manager->clear();          // Detaches all managed objects; retains repositories.
unset($user);
```

`save()` retains its immediate flush behavior. For imports, read one bounded
source page, preload related entities once for that page, process it, then flush,
clear, and release retained lists/lookups before the next page. Reload related
entities after clearing. Persist both new related models using object setters,
or deliberately configure cascade persist. Normal Doctrine callbacks still run.
Fewer flushes do not combine all model writes into one INSERT.

`persist()` retains the caller's connection/transaction and never commits or
retries writes. Handle rollback at the existing boundary. After manager
replacement, reacquire entities and repositories. Missing native generated
composite-ID components explicitly reject deferred persistence; use their
existing immediate `save()` path and reload before managed updates. Complete
explicit composite IDs can be deferred. See [the bounded import example and
failure rules](docs/QUERIES.md#deferred-persistence-and-bounded-imports).

### 1.8 Calculate a typed aggregate report

For the [payment/customer schema and DTO](docs/AGGREGATES.md), reuse entity filters and execute
only the requested grouping keys and aggregate values:

```php
$rows = PaymentQuery::create($manager)
    ->filterByTenantId($tenantId)
    ->filterByIsPaid(true)
    ->aggregate()
    ->groupByCustomerId()
    ->sumAmountCents('totalPaidCents')
    ->countRows('paymentCount')
    ->havingSumAmountCents('100000', Comparison::GREATER_EQUAL)
    ->orderBySumAmountCents(SortDirection::DESC)
    ->findAs(CustomerPaymentSummary::class);
```

Aliases match typed DTO constructor parameters. Exact-input SUM/AVG values are strings;
ungrouped empty input and nullable fields can produce NULL. One SELECT returns the group list
without entity hydration. Apply filters before `aggregate()`. See the guide for type contracts,
source snapshots, safe to-one joins, generated-file rebuilding, and database precision limits.

### 1.9 Filter and fetch through typed relationship scopes

For the [task/owner/team schema](docs/RELATIONSHIPS.md), choose the SQL purpose before
filters and close each scope on the retained parent:

```php
$tasks = TaskQuery::create($manager)->filterByTenantId($authorizedTenantId);
$owner = $tasks->useOwnerQuery()->asInnerJoin(fetch: true)->filterByIsActive(true);
$owner->useTeamQuery()->asInnerJoin(fetch: true)->filterByName('Support')->end();
$owner->end();
$tasks->useReviewerQuery()->asLeftJoin(fetch: true)->end();
$results = $tasks->orderById()->find();
```

Use `asExists()` or `asNotExists()` when only presence/absence matters. Joined filters
normally go in WHERE; `asJoinCondition()` explicitly uses ON and requires a nonfetching
join. `end()` returns void. Rebuild related scopes and the generated `JoinType` enum with
query bases. The guide covers aliases, optional paths, supported shapes, and naming changes.

### 1.10 Iterate large results

Use a dedicated read manager and release each batch after processing:

```php
$query = ReportRowQuery::create($readManager)->filterByTenantId($authorizedTenantId);
foreach ($query->orderById()->limit(1200)->batches(batchSize: 500) as $rows) {
    foreach ($rows as $row) {
        // Write or process this model without retaining every output row.
    }
    $readManager->clear();
    unset($rows, $row);
}
```

This caps the total at 1,200 models and reads at most 501 roots per SELECT, without COUNT
or OFFSET. A single scalar key completes nonnullable root-field ordering. Owning to-one
fetches are supported. `iterate()` instead uses one SELECT and incremental hydration;
the driver may buffer the full result. Neither API flushes or clears automatically.
The caller owns manager, connection, and iterator cleanup. See [iteration](docs/QUERIES.md#large-result-iteration)
for supported shapes and the [complete CSV example](docs/examples/export-report-rows.php).

## 2. Build and run migrations

Migration files normally live in `migrations/`. Both SQL and PHP versions use the
same Doctrine migration history and run in version order. Use the actual generated
class names; `VersionYYYYMMDDHHMMSS` below is a placeholder.

### 2.1 Initial schema for a new, empty database

After defining the XML and running `build`:

```sh
vendor/bin/commonorm migrations:diff --from-empty-schema
# Open the generated file and review its up() and down() SQL.
vendor/bin/commonorm migrations:migrate --dry-run
vendor/bin/commonorm migrations:migrate
vendor/bin/commonorm orm:validate-schema
vendor/bin/commonorm migrations:up-to-date
```

For an **existing Propel database**, follow the [import and baseline guide](docs/MIGRATING-FROM-PROPEL.md)
instead of executing an initial CREATE TABLE migration over existing tables.

### 2.2 Change a model and generate SQL

For example, add this field inside the existing `User` XML entity:

```xml
<field name="displayName" column="display_name" type="string" length="120" nullable="true"/>
```

Then:

```sh
vendor/bin/commonorm build
vendor/bin/commonorm migrations:diff
# Review the generated SQL and give getDescription() a useful description.
vendor/bin/commonorm migrations:migrate --dry-run
vendor/bin/commonorm migrations:migrate
vendor/bin/commonorm orm:validate-schema
vendor/bin/commonorm migrations:up-to-date
```

`migrations:diff` compares the current database with the XML-derived target schema.
Review pending migrations first: unapplied schema changes can appear again in a
new diff. SQL is specific to the configured database platform.

MySQL schema changes can commit implicitly. Keep SQL schema changes and subsequent
PHP data changes in separate versions, with the schema version first. Preserve the
generated scaffold's transaction settings. Removing an XML model makes its table
unmanaged; it does not automatically generate a DROP TABLE migration.

### 2.3 Write SQL explicitly

```sh
vendor/bin/commonorm migrations:generate
```

Edit the generated class. For example, after the `display_name` column exists,
replace its `up()` and `down()` methods with:

```php
/** Fill missing display names using each user's existing name.
 * @param Schema $schema Database schema supplied by Doctrine.
 * @return void
 * @throws \Exception If the queued SQL cannot be executed.
 */
public function up(Schema $schema): void
{
    $this->addSql('UPDATE users SET display_name = name WHERE display_name IS NULL');
}

/** Reject reversal because the original null values were not retained.
 * @param Schema $schema Database schema supplied by Doctrine.
 * @return void
 * @throws \Doctrine\Migrations\Exception\IrreversibleMigration Always.
 */
public function down(Schema $schema): void
{
    $this->throwIrreversibleMigrationException('Original display names were not retained.');
}
```

Keep the scaffold's `use Doctrine\DBAL\Schema\Schema;` import and update its
description. Queue SQL with `addSql()` so Doctrine can preview it. Run it using the
same `migrations:migrate --dry-run` and `migrations:migrate` sequence.

### 2.4 Execute PHP using typed models

Use this as an **alternative** to the SQL backfill above when the change needs PHP
logic. The nullable `displayName` field and its schema migration must already exist.

```sh
vendor/bin/commonorm migrations:generate-data
```

Keep the generated namespace and class name. Add these imports:

```php
use App\Database\entities\User;
use Doctrine\ORM\EntityManagerInterface;
```

Replace the scaffold's description and `migrateUp()` method with:

```php
/** Describe the data change in migration status and execution output.
 * @return string Purpose of this migration.
 */
public function getDescription(): string
{
    return 'Populate missing user display names from existing names';
}

/** Fill missing display names after the column has been added.
 * @param EntityManagerInterface $manager Manager sharing the migration connection and transaction.
 * @return void
 * @throws \Exception If querying or saving a user fails.
 */
protected function migrateUp(EntityManagerInterface $manager): void
{
    $repository = User::getRepository($manager);
    foreach ($repository->query()->filterByDisplayName(null)->find() as $user) {
        $user->setDisplayName($user->getName());
        $repository->save($user);
    }
}
```

The scaffold already imports `EntityManagerInterface`; keep only one copy. Replace
its placeholder `LogicException` with your implementation. This example loads all
matching users; plan batching for large datasets.

```sh
vendor/bin/commonorm migrations:list
vendor/bin/commonorm migrations:migrate --dry-run
vendor/bin/commonorm migrations:migrate
vendor/bin/commonorm migrations:up-to-date
```

Use the **supplied manager** so writes share the runner's transaction. The
`DataMigration` base skips `migrateUp()` and `migrateDown()` during a dry run, so a
preview does not test your PHP business logic. Verify the real change against an
owned development/test database. Arbitrary PHP writes in ordinary Doctrine
`up()`, `preUp()`, or `postUp()` methods do not receive this protection.

A failed transactional data migration rolls back and remains pending. Writes are
not retried automatically. Rollback is irreversible by default; implement a
documented `migrateDown(EntityManagerInterface $manager): void` only if you can
safely restore the prior values. Generate sequential versions at different seconds
if the CLI reports a timestamp collision.

## 3. Key commands

| Command after `vendor/bin/commonorm` | Purpose |
| --- | --- |
| `list` | List available commands. |
| `COMMAND --help` | Show a command's arguments and options. |
| `init --namespace='App\Database'` | Create or complete shared configuration and directories. |
| `model:create User --table=users` | Create a model's editable XML mapping. |
| `build` | Regenerate PHP bases and create missing concrete classes. |
| `build --check` | Check generated output without writing files. |
| `orm:info` | List mapped entities. |
| `orm:mapping:describe 'App\Database\entities\User'` | Inspect one entity's mapping. |
| `orm:validate-schema --skip-sync` | Validate mappings without checking database schema synchronization. |
| `orm:validate-schema -v` | Validate mappings and schema; print SQL differences. |
| `orm:schema-tool:update --dump-sql` | Preview physical schema differences. |
| `orm:schema-tool:create --dump-sql` | Preview table creation for an empty database. |
| `migrations:diff` | Generate SQL from database/mapping differences. |
| `migrations:diff --from-empty-schema` | Generate a complete initial schema migration. |
| `migrations:generate` | Create a blank SQL migration. |
| `migrations:generate-data` | Create a PHP data migration with dry-run protection. |
| `migrations:status` | Show migration configuration and execution summary. |
| `migrations:list` | List versions and their execution status. |
| `migrations:migrate --dry-run` | Preview pending versions; skip protected PHP data methods. |
| `migrations:migrate` | Apply all pending migrations through the latest version. |
| `migrations:migrate 'App\Database\migrations\VersionYYYYMMDDHHMMSS'` | Migrate forward or backward to a specific version. |
| `migrations:migrate prev --dry-run` | Preview rollback to the previous version. |
| `migrations:migrate prev` | Run rollback after reviewing the affected `down()` implementation. |
| `migrations:up-to-date` | Check whether migration versions are pending; does not check schema drift. |
| `fixtures:create ExampleFixture` | Create a fixture class. |
| `fixtures:load` | Load fixtures, appending by default. |
| `fixtures:load --purge` | Remove mapped table data before loading fixtures. |
| `propel:import schema.xml` | Import supported Propel definitions into standard XML. |
| `propel:baseline 'App\Database\migrations\VersionYYYYMMDDHHMMSS'` | Verify an existing imported schema and record its reviewed initial version without executing it. |

Use migrations for deployed databases. Schema-tool creation is useful for empty,
disposable databases. A rollback may discard data; inspect its implementation
before executing it. Commit reviewed XML, generated PHP, concrete application
classes, and migration files together with the application change.

For package development in this commonorm checkout, use `php bin/commonorm` when
inspecting CLI help and run `composer test -- --exclude-group mysql` for the
non-MySQL suite. Model examples above belong in a consuming application.
