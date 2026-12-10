# Migrate a Propel project to commonorm

This guide starts with an application that still uses Propel. Install the reusable package and generate the new model API from the application's schema; no preexisting handwritten Doctrine implementation is required.

## 1. Establish the starting point

**All existing Propel migrations must already be successfully applied to the database.** Commonorm starts from that point forward. The importer prints this assumption and includes it in `propel-import-report.md`. It does not inspect or replay Propel migration classes.

Keep the old schema, migration files, migration bookkeeping, and handwritten models available for reference. Take the normal backup used for a database migration. Run the application's existing tests before changing its persistence code. Work against an owned development/test database while validating the import.

For an existing commonorm installation, see [association-identifier reference upgrades](REFERENCES.md#5-consumer-upgrade-and-regeneration). Updating the package and rebuilding bases does not rewrite handwritten `EntityManager::getReference()` calls.

## 2. Install and import structure

Install the local Composer package as described in the root README, then:

```sh
vendor/bin/commonorm init --namespace='App\Database'
vendor/bin/commonorm propel:import generated/schema.xml
vendor/bin/commonorm build
vendor/bin/commonorm build --check
```

`init` integrates with the application's shared commonpub `config`: it preserves existing credentials and appends missing commonorm settings. Use `DB_LOGIN` for the database username. Editable mappings default to `schema/`. If the application already initializes commonpub, keep that initialization authoritative. Review the [configuration guide](CONFIGURATION.md) before changing an existing bootstrap or logging setup.

To change a model name while preserving its table:

```sh
vendor/bin/commonorm propel:import generated/schema.xml \
  --rename=activity_stream:Activity
```

The importer preserves the source `phpName` values unless overridden. It writes **editable standard Doctrine XML**, then `build` supplies the replaceable PHP bases and creates concrete classes once. The import report maps old classes to new classes and lists application work still needed. It is a migration aid, not an automatic rewrite of application behavior.

In `propel-import-report.md`, **Previous Propel model** always describes the source class. An explicit `phpName` keeps its spelling; when omitted, Propel's default underscore rule derives the name (`labels_visitors` becomes `LabelsVisitors`, and `labels_API_entries` becomes `LabelsApiEntries`). The source namespace is prepended when present. Without one, the report shows the unqualified class name. **New concrete model** uses the target name and configured namespace. A target `--rename` never changes the previous-class column.

For a source namespace of `Example\Legacy`, importing `labels_visitors` without `phpName` and with `--rename=labels_visitors:AudienceLink` produces:

| Table | Previous Propel model | New concrete model |
| --- | --- | --- |
| labels_visitors | Example\Legacy\LabelsVisitors | App\Database\entities\AudienceLink |

The target namespace in this example is configured as `App\Database`. This report correction describes original source names; target generation keeps its existing naming rules.

Imported features include all types, defaults, nullable/required fields, explicit names, keys, relationships, indexes, and MySQL vendor settings found in the example schema. Enum label order stays unchanged. `default` and `defaultValue` are both recognized. Unknown source features fail rather than being silently omitted. Inspect any rejection before extending the importer.

Database-level MySQL engine/charset/collation values are inherited by each table, with per-table overrides. Supported logical type names are case-insensitive. Numeric declarations such as `int(11) unsigned`, `bigint(20) unsigned`, `float`, and `float unsigned` retain their numeric storage and unsigned options; physical FLOAT uses Doctrine `smallfloat`. `isCrossRef` tables become explicit entities with their composite identifiers, foreign keys, and additional fields preserved. Read [import compatibility](SCHEMA.md#propel-import-compatibility) for the supported forms and examples.

Supported explicit INT/BIGINT overrides take precedence over logical INTEGER/BIGINT widths. For example, `type="BIGINT" sqlType="int unsigned"` imports as Doctrine `integer` with `unsigned=true`, preserving INT UNSIGNED and generating PHP `int` accessors. The reverse override produces physical BIGINT and `int|string` accessors. Lowercase enums retain exact labels, ordinal order, zero/nonzero defaults, and nullability. Check physical definitions and generated signatures when reviewing a fresh import; generation freshness alone does not prove legacy database parity.

Index-level `Index_type=FULLTEXT` creates an actual FULLTEXT index on MySQL. A table-level FULLTEXT hint is accepted and explained in the import report and logger; it does not change every index's type. SQLite still substitutes ordinary indexes with notices. Read the report before continuing. Misspelled attributes remain source errors; fix them in the authoritative schema rather than teaching the importer to guess their meaning.

MySQL imports retain explicit temporal defaults and Propel-derived foreign-key indexes and constraint names. Required timestamps do not imply `CURRENT_TIMESTAMP`. A logical Propel `TIMESTAMP` does not establish historical physical storage: use explicit temporal `sqlType` declarations when known, or reconcile the reported provisional mapping with existing DDL. Preserve mixed DATETIME/TIMESTAMP storage per column. Defaults, index prefixes, and column collations absent from XML require application-owned mapping corrections from actual database definitions. Existing leftmost index coverage takes precedence over derived supporting indexes. Configure the MySQL driver when importing a MySQL source with no vendor hints; see [schema import details](SCHEMA.md#indexes-and-mysql-table-options). An existing commonorm mapping is never overwritten. If upgrading an earlier import, review these specific differences in an isolated fresh import and transfer only the needed corrections to your application-owned XML before rebuilding.

Before opening the new connection, transfer any SSL options from the old Propel
bootstrap into the shared settings documented in [configuration](CONFIGURATION.md#mysql-ssl-connections).
Init cannot infer options from handwritten PHP. Preserve the existing CA, client
certificate, private-key paths, and server-verification choice explicitly. Web
requests and CLI validation/baseline commands must use those same settings.
Deployment-only certificate files can remain on their deployment hosts.

## 3. Verify the existing database before baselining

Configure commonorm against the development copy of the existing database. Inspect mappings and structural differences:

```sh
vendor/bin/commonorm orm:info
vendor/bin/commonorm orm:validate-schema -v
vendor/bin/commonorm orm:schema-tool:update --dump-sql
```

These inspection commands should establish that the imported target matches the existing mapped tables. **Do not apply a suggested change merely to make the import appear successful.** A difference may reveal importer limitations, unapplied old migrations, or database drift. Explain and resolve it first.

Unmapped tables and the old Propel migration history are outside managed-table diffs. Their presence does not authorize removing them. The initial generated model API deliberately has no inverse collection compatibility layer.

## 4. Create and record the initial Doctrine baseline

Generate a complete initial migration from the reviewed target definition:

```sh
vendor/bin/commonorm migrations:diff --from-empty-schema
```

Review that migration. It is useful for creating this schema in a **new empty database**. On the existing fully migrated database, record the initial version without executing its CREATE TABLE statements:

```sh
vendor/bin/commonorm propel:baseline 'App\Database\migrations\VersionYYYYMMDDHHMMSS'
```

Use the actual class printed by Doctrine. `propel:baseline` requires the class to exist, checks that mapped tables match the imported definition, prints the all-Propel-migrations-applied assumption, and delegates the version write to Doctrine's own version command. If the schemas differ, it prints the SQL differences and refuses to mark the version. It never executes those differences or old Propel migrations.

For a genuinely new empty database, execute the initial migration normally instead:

```sh
vendor/bin/commonorm migrations:migrate --dry-run
vendor/bin/commonorm migrations:migrate
```

Review the inverse migration too. Dropping a table is a structural inverse, not a way to recover its data.

## 5. Port handwritten behavior

Generated bases supply mechanical data access. Port domain behavior into concrete entities, concrete queries, and concrete repositories. Controllers continue to translate frontend request/response DTOs.

| Previous caller | New caller |
| --- | --- |
| `$user->save()` | `User::getRepository($manager)->save($user)` |
| Repeated saves inside an import | `User::getRepository($manager)->persist($user)`, with explicit bounded manager `flush()`/`clear()` boundaries |
| `$user->delete()` | `User::getRepository($manager)->remove($user)` |
| `UserQuery::create()->findPk($id)`, or a plain `filterById($id)->findOne()` | `User::getRepository($manager)->findPk($id)` for a single complete key with no additional predicates |
| Repeated plain primary-key reads, including repeated misses | Retain `User::getRepository($manager)->findPks($ids)` within the request/job and read its completed membership with `get($id)` |
| `UserQuery::create()->filterByEmail($email)->delete()` | Same typed query shape; selects models and removes through Doctrine, then flushes once |
| Bounded cleanup that needs no ORM hooks/cascades | `UserQuery::create($cleanupManager)->filterByEmail($email)->orderById()->limit(500)->deleteBulk()` |
| `UserQuery::create()->filterByEmail($email)->exists()` | Same typed query shape; one scalar SELECT with no entity loading or `postLoad` event |
| `UserTableMap::COL_IS_DELETED_FALSE` | `User::IS_DELETED_FALSE` |
| `Criteria::GREATER_EQUAL` | Generated project `Comparison::GREATER_EQUAL` |
| `Criteria::DESC` | Generated project `SortDirection::DESC` |
| `getCreated('Y-m-d')` | `getCreated()?->format('Y-m-d')` at the presentation boundary |
| `$owner->getChildren()` | Child query filtered by the authorized owner, with explicit ordering |
| Repeated child queries for many authorized owners | Generated child repository `findByOwnerIds($ids)` and retained `ChildLookup` lists |
| Join children only to test for a matching row, then recover unique parents | Parent `useChildQuery()->asExists()->...->end()` with all same-child restrictions inside that scope |
| Exclude parents with matching children | Parent `useChildQuery()->asNotExists()->...->end()` |

For related-record predicates, replace the illustrative `Child` with the actual child model name.
The generated method comes from its owning association; no inverse parent collection is needed.
If one child type has multiple associations to that parent, use the generated association-specific
name, such as `useCommunicationViaSourceFileQuery()`.

After upgrading, run `vendor/bin/commonorm build` and `vendor/bin/commonorm build --check`.
The new `query/child/<Model>ChildQuery.php` files extend concrete query classes and are generated,
replaceable output. Concrete queries remain preserved and must be extendable, with no conflicting
mode/end methods. Keep query constructors fresh and apply filters after opening a child. Review
custom methods reused in child scopes: replace hardcoded root `e` expressions with
`$this->rootAlias`, and use the assigned child join aliases for joined predicates.

Choose `asExists()` or `asNotExists()` explicitly, add all restrictions that must match one child,
and call `end(): void` before continuing with the retained parent. Replacing/clearing a named
parent OR group removes its child bindings; completed parent clones remain independent. Child
scopes reject limits, ordering, fetch selections, and execution. Remove root DISTINCT/collection
pagination only after confirming no other join still multiplies roots. A supported ordinary page
uses two SELECTs; MySQL timing still depends on the execution plan. This API change requires no
schema migration by itself. See [related-record predicates](QUERIES.md#related-record-exists-and-not-exists)
for complete examples and supported shapes.

Generated repository `findPk()` delegates to Doctrine's inherited `find()` and returns the concrete entity or `null`. Integer keys accept `int`, string/GUID keys accept `string`, and BIGINT accepts `int|string` without casting numeric strings. A single association-derived key accepts its root scalar type, including supported derived chains. An unmanaged existing key loads from the database; subsequent lookups in the same manager reuse the object without another SELECT. Missing rows return `null` and are not separately cached.

Use this only for a plain complete-key lookup. Keep authorization, tenant, deletion/state, and date predicates in existing filtered queries; `findPk()` does not apply them. It also does not flush or refresh: managed objects retain unflushed changes, and persisted assigned-key objects can be returned before their rows are inserted. Filtered queries still execute against database state. Manager clearing and replacement retain their existing ownership rules. See [primary-key lookups](QUERIES.md#look-up-a-primary-key).

Composite-key models receive no generated `findPk()`, including generated-component and mixed association keys. Retain inherited `find()` with every identifier component or a query filtering every component. After updating commonorm, run `vendor/bin/commonorm build` and `vendor/bin/commonorm build --check`. Rebuilds refresh repository bases and preserve concrete entity/query/repository files. Review any handwritten `findPk()` method against the new generated signature before loading rebuilt classes. No database migration is needed solely to add this PHP method.

Generated `findPks()` returns a typed `PrimaryKeyLookup<TKey, Model>` with
`getRequestedIds()`, `getResults()`, and `getMissingIds()`. `get($id)` returns a
found entity, null for a requested missing row, or throws `InvalidArgumentException`
for an unrequested key. Unlike a Propel collection, this result records known
absence and preserves first-request order after deduplication. Result reads
execute no SQL. Batch selection uses at most 900 identifier parameters per chunk;
partially matched string/GUID chunks can add one bounded collation check. Keep
text keys in their stored spelling and preserve BIGINT digits as `int|string`.
See [batch lookups](QUERIES.md#batch-primary-key-lookups) for normalization rules
and supported key types.

Port plain repeated reads deliberately: batch membership comes from stored rows,
so unflushed assigned-key inserts remain absent even when `findPk()` can reuse
them. Managed hits retain their unflushed values. A later insert needs a new batch
to change known absence, and batches spanning chunks do not promise a single
database snapshot. Results belong to the request/job; discard them with the old
manager. This introduces no repository or global absence cache. Composite and
unsupported key batches explicitly throw `LogicException`; keep complete
identifier lookups for those models. Rebuild bases and check handwritten
`findPks()` signatures before loading the updated classes. The PHP API addition
alone requires no database migration.

For repeated child reads, an owning `owner` association with scalar accessor
`ownerId` generates `Child::getRepository($manager)->findByOwnerIds($ownerIds)`.
Its typed `ChildLookup<TKey, Child>` provides `get($ownerId)` lists,
`getRequestedIds()`, and `getEmptyIds()`. Every requested key has a complete list
ordered by all child primary-key components ascending. Existing owners without
children and nonexistent owners both return `[]`; unrequested keys throw
`InvalidArgumentException`. Result reads execute no SQL. Selection uses at most
900 unique owner-key parameters per chunk, with a possible bounded text-collation
check. Child counts are not capped by that parameter limit.

Fetch independent payments, dynamic fields, emails, and phones separately.
Loading their entities through these batches does not initialize a parent's
Doctrine collection. Replace repeated collection reads with explicit result
lists where appropriate. Keep authorization, tenant/date/state rules, balance
logic, and unsaved defaults in their existing application operations. Repository
batches respect enabled Doctrine filters; independent query predicates do not
apply. Batches retain managed edits without flushing. Stored foreign keys define
group membership even when a managed child has an unflushed owner change. Later
writes and filter changes need a new batch. Discard results at request/job
boundaries, as with `PrimaryKeyLookup`.

Supported owner keys follow the `findPks()` identity rules, including exact
stored foreign-key spelling for text and lossless BIGINT normalization. Derived
owner keys and composite child keys are supported. Existing restrictions still
reject composite owner relationships and unsupported mappings. Other unsupported
generated scalar owner types explicitly throw `LogicException` from the batch
method. Rebuild and check bases, then review handwritten `findBy...Ids()` method
signatures. No database migration is needed solely for this API addition. See
[child batches](QUERIES.md#batch-child-lookups) for examples and exact boundaries.

Use `exists()` for a boolean presence check. It retains criteria and typed bindings, overrides any existing limit (including zero), and leaves the source query unchanged. A concrete query's offset still applies: ordinary joins skip SQL rows, while `distinct()` and collection pagination skip distinct roots. The check omits ordering only on its clone and bypasses the collection paginator. Earlier commonorm versions delegated to `findOne()` and could run `postLoad`; callers that need a loaded model or its load hooks must use `findOne()` or `requireOne()`. See [existence checks](QUERIES.md#ordering-and-results).

For large cleanup jobs, `deleteBulk()` selects complete scalar identifiers and deletes them together, usually one SELECT plus one DELETE for 500 single-column keys. It requires an explicit limit, retains filters/root ordering/offsets, appends missing identifier tie breakers, and chunks DELETEs at 900 identifier parameters. Scalar composite keys and mapped owning to-one joins are supported; association-based keys, multiplying/arbitrary joins, grouping, and non-root ordering are rejected before SQL. It returns actual root deletions and bypasses ORM events, ORM removal cascades, and implicit optimistic-version checks. Database constraints/cascades still apply.

Use a dedicated empty cleanup manager from `$project->createManager($manager->getConnection())` and close it afterwards. Reusing a manager with managed or pending work requires `deleteBulk(allowStaleManagedState: true)` and an explicit plan to discard or reconcile stale objects before further use. Bulk deletion never flushes or clears that work. It retains the caller's transaction; roll back that transaction at the existing error boundary if a chunk fails. Without a caller transaction, it owns and rolls back the whole batch on failure. Writes are never retried. See [the complete cleanup example and limits](QUERIES.md#bounded-bulk-deletion) before replacing existing deletion calls.

Named filters and sort methods remain familiar:

```php
use App\Database\Comparison;
use App\Database\SortDirection;
use App\Database\entities\User;
use App\Database\query\UserQuery;

$users = UserQuery::create($manager)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->filterByCreated($cutoff, Comparison::GREATER_EQUAL)
    ->orderByLastName(SortDirection::ASC)
    ->orderById()
    ->find();
```

Port save/delete hooks, validation, timestamp assignment, side effects, exports, workers, and cleanup order explicitly. Inspect executable templates as well as PHP controllers. Parent-template imports may not apply to separately compiled child templates. An entity reference is not an authorization check. Keep existing ownership checks and deletion constraints.

Use the [query guide](QUERIES.md) when porting searches. Chained filters combine with AND; protected named OR groups support `A AND (B OR C)` and replacement of a domain search. Use protected `bindValue()`/`appendCondition()` with Doctrine's expression builder for compound conditions such as `(status matches AND date is older) OR (another status matches AND another date is older)`. Named groups cannot nest, and Propel's `_or()`/`condition()`/`combine()` methods are not implemented. Keep search methods in concrete query classes and native SQL or separately owned DQL in named concrete repository methods. Direct builder WHERE changes can be lost when later generated filters rebuild the condition. Follow the guide's supported custom-expression and parameter-binding examples.

Port pagination policy deliberately. `paginate($page, $size)` stays strict. Use `paginate($page, $size, PaginationMode::PROPEL)` with the package's `Query\PaginationMode` to retain page zero as an unlimited result, negative pages as the first window, and past-last-page clamping. `Page::getLinks()` supplies the five-link navigation window used by existing templates. Add `distinct()` or `withCollectionPagination()` when custom joins multiply roots; verify that each page contains the expected distinct models and exports remain unlimited. See [pagination](QUERIES.md#pagination-limits-and-clones).

When porting repeated import saves, choose the flush boundary explicitly.
`persist()` validates the repository model and delegates to Doctrine without
flushing; `save()` still flushes immediately, including unrelated pending work.
Read one bounded source page, preload its related models, process it, then flush
and clear. Release retained source/lookup/entity references too. Reload owners
after clearing, since earlier objects are detached. Repositories remain valid
after clearing the same manager; replacing that manager requires new repository
references. Use object relationship setters and explicitly persist new related
models while their generated IDs are unavailable. IDs become available at flush
for ordinary identity mappings; fewer flushes do not imply one multi-row INSERT.

Native generated composite components are a deliberate exception. A missing
component causes `persist()` to throw `LogicException` before SQL or scheduling.
Use the existing immediate `save()` insertion, then reload the complete key
before managed updates. Fully supplied composite identifiers can be deferred.
Keep caller transactions and rollback at their existing boundary; recovery never
replays writes. See [the full bounded import example and transaction
rules](QUERIES.md#deferred-persistence-and-bounded-imports).

Run `vendor/bin/commonorm build` and `vendor/bin/commonorm build --check` after
updating commonorm. Builds refresh generated bases and preserve concrete files.
Review handwritten `persist()` signatures against the inherited
`persist(EntityInterface $model): void` contract before loading updated classes.
This PHP API addition alone requires no database migration.

For workers, use `Project::beginJob()` for a fresh identity map on the same connection. Install an explicit replacement through `Project::useManager()` so cached default lookups and static queries agree. Use `recoverAfterFailure()` only after handling the failed operation; it replaces a closed default without retrying writes. Old entity and repository references must be discarded. See [manager lifecycle](QUERIES.md#manager-lifecycle).

Commonorm does not generate a backend switch, dual writes, ActiveRecord instance persistence, or frontend compatibility DTOs. Retained Propel classes can support independent test comparisons while callers migrate component by component.

## 6. Generate future schema and PHP data migrations

Edit XML, rebuild, and generate a reviewed SQL migration:

```sh
vendor/bin/commonorm build
vendor/bin/commonorm migrations:diff
```

Mapped-table column/index changes participate in diffs. Removing an entire XML mapping makes that table unmanaged, so it is deliberately protected from automatic DROP TABLE generation. To remove a table, write an explicit reviewed SQL migration and update its application callers/mapping together. Do not use the ownership filter as an implicit deletion instruction.

For a PHP data update after the required schema change:

```sh
vendor/bin/commonorm migrations:generate-data
```

Implement its protected `migrateUp()` using the supplied manager and generated model API:

```php
/** Populate the new classification on existing users.
 * @param EntityManagerInterface $manager Runner-owned manager sharing its transaction.
 * @return void
 * @throws \Exception If a query or write fails.
 */
protected function migrateUp(EntityManagerInterface $manager): void
{
    $repository = User::getRepository($manager);
    foreach ($repository->query()->filterByClassification(null)->find() as $user) {
        $user->setClassification(User::CLASSIFICATION_EXISTING);
        $repository->save($user);
    }
}
```

This illustrates a column you have already added to that application's XML. Select predicates that preserve already processed data if a migration must be retried. For large datasets, design batching deliberately rather than loading an unbounded result set.

The package's `DataMigration` final `up()`/`down()` boundaries receive the actual dry-run flag from Doctrine's execution event. They skip PHP write methods during dry runs. Each data version gets a fresh manager on the runner's existing connection, so ORM writes participate in its transaction. An uncaught failure prevents recording the version. A failed transactional write rolls back. There is no automatic write retry.

Keep data operations in this dedicated data-migration class. Arbitrary PHP writes in ordinary Doctrine `up()`, `preUp()`, or `postUp()` methods do **not** gain dry-run protection: Doctrine calls those methods during previews too. The generated data scaffold fails until implemented, and rollback is explicitly irreversible unless the author supplies `migrateDown()`.

MySQL DDL implicitly commits. SQL migration scaffolds therefore disable the transactional flag for MySQL. Keep schema changes and later transactional PHP data changes in separate ordered versions. SQL output is specific to the selected database platform.

## 7. Replace fixture/schema tooling

For audit models with a generated component inside a composite identifier, keep the `commonormGenerated` mapping and generate repositories through `build`. The package handles native ID insertion on MySQL and SQLite using the current manager connection; application workflows can create audit records internally without fixture-assigned IDs. Reads and managed removal still use the complete identifier. See [generated composite identifiers](SCHEMA.md#generated-composite-identifiers) for the XML, save example, and transaction limits.

Rebuild existing bases and review SQLite schema differences before reusing older test databases. Current SQLite tools use a generated integer primary key plus a unique index on the complete identifier. `INTEGER PRIMARY KEY` generates IDs; `AUTOINCREMENT` adds protection against automatic reuse of committed IDs after deletion. Retained legacy tables can support insertion while still lacking the full-pair unique index. Expose that difference in a reviewed migration, apply it, and require empty follow-up diffs. Former package schemas with physical composite keys need a reviewed conversion; duplicate `id` values across files block conversion and must not be silently renumbered. Inspect actual legacy DDL for its ID reuse policy. Recreate disposable fixture databases with the current tools when appropriate.

```sh
vendor/bin/commonorm fixtures:create ExampleFixture
```

Implement the standard Doctrine `FixtureInterface::load(ObjectManager $manager)` method with concrete models and named setters. Doctrine's `DependentFixtureInterface` and fixture references can express dependencies.

```sh
vendor/bin/commonorm fixtures:load
vendor/bin/commonorm fixtures:load --purge
```

The first appends. The second explicitly removes mapped table data before loading fixtures. For independently expected migration tests, retain a trusted legacy schema snapshot or expected SQL/data cases rather than generating every expected result from the same new mapping being tested.

## 8. Validate the application's cutover

1. Test generated column methods, stored ordinals, defaults, immutable dates, identifiers, and relationships.
2. Compare affected queries against independently expected rows and retained Propel behavior where useful.
3. Test populated and empty views, authorization, related-record isolation, exports, background jobs, deletion order, and file/document cleanup.
4. Confirm pagination leaves exports unlimited and joins avoid one extra query per result row.
5. Start a fresh manager at each request/job boundary. Preserve caller-owned transactions for inline operations.
6. Run the application's complete required suites and its actual database integration checks.
7. Remove Propel runtime/tooling dependencies only after the application's callers and fixture/schema setup no longer need them. Keep historical migration records available.

The package's own tests establish its generator/runtime behavior. They do not establish that a consuming application's controllers, templates, domain hooks, or deployment have been migrated correctly.
