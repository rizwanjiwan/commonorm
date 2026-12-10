# Using generated queries

Generated queries expose named methods such as `filterByEmail()` and `orderById()`. Each method updates Doctrine's query builder immediately. Keep application searches in concrete query classes and specialized database operations in concrete repositories. Rebuilding replaces generated bases and preserves those concrete files.

Examples use the `App\Database` namespace and the `User` mapping from the [README](../README.md). The phone, created, and deletion examples additionally require mapped `phone`, `created`, and ordinal-enum `isDeleted` fields. Relationship examples assume a `Post` entity with an owning `user` association as described in the [schema guide](SCHEMA.md#owning-relationships). Only methods for fields and relationships present in your XML are generated.

## Start a query

Load Composer and bootstrap the project once at the request or job boundary:

```php
use App\Database\Comparison;
use App\Database\SortDirection;
use App\Database\entities\User;
use App\Database\query\UserQuery;
use rizwanjiwan\commonorm\Runtime\Project;

require __DIR__.'/vendor/autoload.php';

$project = new Project(__DIR__);
$manager = $project->getDefaultManager();

$query = UserQuery::create($manager);
$users = $query->filterByName('Ada')->orderById()->find();
```

The generated project `Comparison` and `SortDirection` enums are the types accepted by its generated methods. Import these project enums, rather than passing operator strings or the package's own enums.

A repository supplies the same concrete query type using its own manager:

```php
$repository = User::getRepository($manager);
$users = $repository->query()->filterByEmail('ada@example.test')->find();
```

Each `create()` or repository `query()` call starts an independent query. `getDefaultManager()` also binds the manager to the current scope, allowing `UserQuery::create()` and `User::getRepository()` without explicit manager arguments. Prefer explicit arguments when the caller owns a particular manager or transaction. Bind a fresh manager at each request/job boundary; see the [bootstrap rules](../README.md#application-bootstrap-and-queries).

The following snippets assume the imports and manager above unless a full class is shown.

## Deferred persistence and bounded imports

Repositories provide two model-validated write boundaries:

| Method | Behavior |
| --- | --- |
| `persist($model): void` | Register a new or managed model through Doctrine without flushing. The caller chooses when to flush. |
| `save($model): void` | Persist the model and immediately flush the manager's entire pending unit of work, including unrelated changes. |

Both methods reject a different model with `TypeError`. Ordinary `persist()` uses
Doctrine's existing rules and exceptions. It does not insert a row, call `flush()`
or `clear()`, commit a transaction, replace the manager, or retry a failed write.
Normal `prePersist` callbacks and configured persistence cascades still run;
application listeners remain responsible for their own queries and side effects.
Required database values can fail later at flush. Assigned identifiers must meet
Doctrine's requirements when the model is registered.

```php
$repository = User::getRepository($manager);
$user = (new User())->setName('Ada')->setEmail('ada@example.test');
$repository->persist($user);
$idBeforeFlush = $user->getId(); // null for an ordinary IDENTITY mapping.
$manager->flush();
$idAfterFlush = $user->getId();  // Database-generated identifier is now available.
```

Reads do not flush this pending work. Database queries still select stored rows;
managed objects can contain unflushed values. A flush writes all pending changes
on that manager, not just models from the repository used most recently. Keep an
import's work on an appropriate manager, using explicit manager arguments. An
independent manager can be created with
`$project->createManager($manager->getConnection())` when it must share the caller's
connection without flushing another manager's pending work.

### New related models

Use the object relationship setter while a new parent's generated ID is still
null. Explicitly persist both models, or deliberately configure cascade persist
in XML. A foreign key alone does not enable that cascade. For a mapped `Post`
with a `title` field and an owning `user` association:

```php
use App\Database\entities\Post;

$user = (new User())->setName('Ada')->setEmail('ada@example.test');
$post = (new Post())->setTitle('First post')->setUser($user);
User::getRepository($manager)->persist($user);
Post::getRepository($manager)->persist($post);
$manager->flush(); // Doctrine orders these ordinary inserts and assigns their IDs.
```

Do not pass a null generated ID into a scalar relationship setter or an ID-based
query filter. Resolve that dependency with an object reference where supported,
or an explicit earlier flush. Existing identifier and relationship restrictions
still apply; see [owning relationships](SCHEMA.md#owning-relationships).

### Read, preload, process, flush, clear

Read only one bounded source page, preload related models for that page, process
it, flush once, then clear the manager and release retained entities/lookups.
The following example assumes independently mapped `ReportRow` models with
immutable integer `id`, scalar integer `ownerId`, and string `label` fields;
`Owner` has one integer ID; `Record` has an ordinary generated ID, a `label`, and
an owning `owner` association. Application validation supplies any other required
values. The source and destination are on this manager's existing connection.

```php
use App\Database\Comparison;
use App\Database\entities\Owner;
use App\Database\entities\Record;
use App\Database\entities\ReportRow;

$batchSize = 100;
$cursor = null;
$sourceRepository = ReportRow::getRepository($manager);
$ownerRepository = Owner::getRepository($manager);
$recordRepository = Record::getRepository($manager);
do {
    $query = $sourceRepository->query()->orderById()->limit($batchSize);
    if ($cursor !== null) { $query->filterById($cursor, Comparison::GREATER_THAN); }
    $rows = $query->find();
    $hasRows = $rows !== [];
    if ($hasRows) {
        $ownerIds = [];
        foreach ($rows as $row) { $ownerIds[] = $row->getOwnerId(); }
        $owners = $ownerRepository->findPks($ownerIds);
        foreach ($rows as $row) {
            $owner = $owners->get($row->getOwnerId());
            if ($owner === null) {
                throw new \RuntimeException('Missing import owner '.$row->getOwnerId().'.');
            }
            $record = (new Record())->setOwner($owner)->setLabel($row->getLabel());
            $recordRepository->persist($record);
            $cursor = $row->getId();
        }
        $manager->flush();
        $manager->clear();
        unset($owners, $row, $owner, $record);
    }
    unset($rows, $query, $ownerIds);
} while ($hasRows);
```

The cursor advances through stable source IDs instead of using an ever-growing
offset. Choose source predicates, domain validation, duplicate-import handling,
and any durable checkpoint at the application's existing boundaries. Publish a
checkpoint only after its writes have committed. For an external report source,
fetch one bounded page from that source; splitting a fully loaded report with
`array_chunk()` does not bound the memory used to read it.

`clear()` detaches every managed model and discards any unflushed work. Always
flush first when that work should be retained. Reuse repositories after clearing
the same manager, but reload related models for the next chunk. Do not pass an
old detached owner into the next chunk's models. Retained lookup results, source
lists, and loop variables can still hold detached objects in PHP, so release
those references too. Large related collections and application listeners also
need their own bounds. Fewer flushes reduce repeated change checking; they do
not promise a single multi-row INSERT. Each ordinary inserted model still uses
its own INSERT in the supported SQLite/MySQL fixtures.

The caller chooses transaction scope. Without an outer transaction, successful
earlier flushes can remain committed when a later chunk fails. With an outer
transaction, flushes remain on that connection and the caller can roll back the
whole operation. Neither repository persistence nor `clear()` commits that outer
transaction. Keep rollback and exception handling at the existing owner; do not
automatically retry failed writes. After a failed flush closes the manager,
resolve its transaction and use `recoverAfterFailure()` explicitly. Reacquire
repositories and entities from the replacement; old references still belong to
the previous manager. See [manager lifecycle](#manager-lifecycle).

### Generated composite identifiers

For a composite identifier with one native generated component, `persist()`
throws `LogicException` if that component is null. It fails before insertion,
registration, or flushing other pending work. Use `save()` for that immediate
native DBAL insert. This existing save path does not attach the original model
to ORM, dispatch ORM insert hooks, or flush other pending models. Reload it by
its complete identifier before managed updates or relationships that need a
managed object. Discard objects carrying assigned IDs after a rollback.

A new model with all composite ID components explicitly supplied can use
`persist()` and an ordinary later flush. A reloaded managed model can also use
it. Do not persist the original object after native `save()` as if it were new.
See [the complete composite-ID contract](SCHEMA.md#generated-composite-identifiers).

## Large-result iteration

Generated entity queries inherit two single-pass read methods. Both snapshot complete query
conditions and parameter bindings when called, then execute only when consumed. Neither method
changes the source query or flushes, clears, detaches, or closes its manager.

| Method | SQL | Important memory limits |
| --- | --- | --- |
| `iterate()` | One SELECT; zero for `limit(0)` | Models hydrate individually. The driver may buffer the complete result, and Doctrine tracks returned models until explicitly released. |
| `batches(500)` | One SELECT per batch, without COUNT or OFFSET | Reads at most 501 roots per SELECT, including lookahead. Clear a dedicated manager and release application references between batches. |

### Read bounded batches

Each later SELECT starts after the last batch's ordering values instead of skipping earlier
rows with OFFSET. This is commonly called keyset pagination.

For this example, `ReportRow` has integer primary key `id`, integer `tenantId`, string `label`,
nonnullable `createdAt`, and an owning `owner` association to `User(id, name)`. An index on
`(tenant_id, id)` supports the filtered ID traversal. Add `(tenant_id, created_at, id)` when
using date ordering. The application owns `$output`, an already opened output stream, and
validates its writes at its existing error boundary.

```php
$readManager = $project->createManager();
$readConnection = $readManager->getConnection();
try {
    // Apply authorization explicitly; a fresh manager does not inherit caller-enabled filters.
    $query = ReportRowQuery::create($readManager)
        ->filterByTenantId($authorizedTenantId)
        ->joinOwner(fetch: true)
        ->orderById();

    foreach ($query->batches(batchSize: 500) as $rows) {
        foreach ($rows as $row) {
            fputcsv($output, [$row->getId(), $row->getLabel(), $row->getOwner()->getName()], ',', '"', '');
        }
        $readManager->clear();
        unset($rows, $row);
    }
} finally {
    try { $readManager->close(); }
    finally { $readConnection->close(); }
}
```

The complete [CSV example](examples/export-report-rows.php) also checks incomplete output writes
and owns its output cleanup. Its owner ID is a scalar, so it uses one bounded related lookup
per batch instead of a fetch join. Fetching supported owning to-one associations in `batches()`
does not require an identifier-window query or a separate SELECT per owner.

`batches()` accepts one scalar integer/string primary key, including GUID and mapped BIGINT
keys. Values retain their mapped representation; string IDs are never cast to integers.
Without explicit ordering, it uses primary-key ASC. Explicit ordering must use distinct,
nonnullable root fields with comparable scalar types: integers, strings/GUIDs, booleans,
and mapped date/time values. A missing primary key is appended ASC
as the final tie breaker, including after descending fields. Decimal, floating-point, native enum,
and custom DBAL ordering types are not supported. The current paginator can round numeric pivots
when binding them, especially with SQLite decimal storage; rejecting those sorts avoids skipped
or repeated rows. Use `iterate()` for those orderings. `orderByCreatedAt()` can traverse tied dates
without losing rows. `orderById(SortDirection::DESC)` traverses identifiers in reverse.

`limit(1200)->batches(500)` returns at most 1,200 models in batches of 500, 500, and 200.
SQL windows include one lookahead root, even in the last capped batch. A positive batch size
below `PHP_INT_MAX` is required. Empty input yields no batches. Five matches with size two
use three SELECTs; four matches use two. Lookahead roots may be hydrated again after a clear.
The iterator captures continuation values before returning a batch, so edits to those returned
models cannot move its cursor. Database changes remain visible according to transaction isolation;
keep ordering fields immutable during traversal. This establishes no fixed snapshot or durable
resume/checkpoint contract. Do not change enabled Doctrine filters while consuming the iterator.

### Read a single SELECT incrementally

```php
$iterator = ReportRowQuery::create($readManager)
    ->filterByTenantId($authorizedTenantId)
    ->joinOwner(fetch: true)
    ->orderById()
    ->iterate();
try {
    foreach ($iterator as $row) {
        fputcsv($output, [$row->getId(), $row->getLabel(), $row->getOwner()->getName()], ',', '"', '');
        // This dedicated read manager has no writes to preserve; release tracked models explicitly.
        $readManager->clear();
        unset($row);
    }
} finally {
    // Release an unfinished iterator too, for example after an output exception or early return.
    unset($iterator);
}
```

The caller still owns manager, connection, and output cleanup, as in the bounded example.
`iterate()` avoids repeated round trips and does not require keyset-compatible ordering or a
single-column identifier. It does not establish bounded driver memory. Choose `batches()` when
bounded SQL results matter, especially with buffered database drivers or batch related lookups.
Avoid issuing other queries on a connection with an unbuffered streaming result still open.

Both APIs require one complete root entity and only mapped owning to-one joins. They reject
collection pagination, collection/arbitrary joins, partial/scalar selections, GROUP BY/HAVING,
offsets, indexed results, inheritance, query hints, and unfinished relationship/OR scopes.
`batches()` additionally rejects composite/association identifiers and nullable, related-field,
computed, repeated, or unsupported-type ordering. Custom batch bindings cannot use Doctrine's
reserved `dctrn_cursor_` prefix. Unsupported shapes fail before a SELECT or partial output.
Batch iteration cannot rewind; start a new call to traverse again. Release the iterator and
application-held models after early termination. Eager mappings/listeners can add SQL and objects
outside these bounds. Keep query logs and output buffers bounded too. Rebuild generated bases
to refresh their inherited API documentation; concrete queries are preserved.

## Bounded CSV exports

Use the complete [CSV export example](examples/export-report-rows.php) when a
report can read roots in ascending immutable integer-ID order. It uses the
generated `batches()` and batch-lookup methods. Copy it into the application
and adapt the namespace, models, authorization, and CSV fields together. It is
an application example, outside the package's public runtime API.

The independent example models have this supported shape:

| Model | Mapped fields | Assumptions |
| --- | --- | --- |
| `ReportRow` | `id`: integer primary key; `tenantId`: integer; `ownerId`: integer; `label`: string | The ID is unique, stable, immutable, and fits a PHP `int`. Tenant membership is checked on every chunk. |
| `Owner` | `id`: integer primary key; `label`: string | Shared reference labels, authorized for every selected root. One owner per root, with no collection fetched. |

`ownerId` is a scalar field in this example. There is no need to traverse an
association or load a child collection. Generate these models normally from
standard XML; the tests create their own mappings and database independently of
any application.

After application authorization supplies `$authorizedTenantId`, a caller can
use the copied file as follows:

```php
use rizwanjiwan\commonorm\Runtime\Project;
use function App\Export\exportReportRows;

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/examples/export-report-rows.php';

$project = new Project(__DIR__);
$written = exportReportRows(
    $project,
    __DIR__.'/tmp/report.csv',
    $authorizedTenantId,
    batchSize: 100,
    maxRows: null
);
```

The application must create the destination directory and validate the path.
The function opens the destination with `wb`, replacing an existing file. A
positive batch size is required; an optional nonnegative `maxRows` stops after
that many data rows. `maxRows: 0` writes only the header without a root SELECT.
Every call starts from the first matching ID; this example has no durable
resume/checkpoint contract. Invalid size options fail before opening output.

### Read, write, and release each batch

The example performs these steps:

1. Create a dedicated manager through `Project::createManager()` without passing
   a connection. This must return a fresh manager and a separate connection.
   The package factory does so. A concrete application factory must preserve
   that ownership policy when using this example.
2. Write the header. Build one query with `filterByTenantId()`, `orderById()`, and
   `limit($maxRows)`, then iterate `batches($batchSize)`. The iterator owns the
   continuation and includes valid zero or negative IDs. Every SELECT retains
   authorization and reads one extra root to detect whether another batch exists.
3. Collect only that batch's owner keys and call `findPks()`. Write each CSV
   record immediately. A scratch stream holds only one encoded row so the
   number of copied bytes can be checked for incomplete output writes. CSV
   quoting uses `fputcsv()` with an explicit empty escape string and CRLF line
   endings. Count a row only after the output accepts it.
4. Clear only the dedicated manager, then unset the root list, lookup,
   keys, and loop variables. Doctrine's `clear()` alone does not free objects
   still held by application variables. The next batch starts without those
   references. Each related lookup is rebuilt for the new batch.
5. Stop when the iterator reaches the end or the explicit row cap. Flush and close the
   output. A `finally` block closes the row buffer, manager, connection, and any
   still-open output on success, exceptions, and early termination.

This loop never calls `paginate()`, a query's `count()`, `flush()`, `beginJob()`,
or `useManager()`. It does not change static query scope. The caller's manager,
connection, transaction, and pending writes remain caller-owned. A separate
connection cannot see those uncommitted writes; export only committed data, or
design a different explicit ownership policy when that is unsuitable. Do not
pass a shared connection to this function or change its factory to return one:
its cleanup closes the connection it owns.

For five matching rows and a batch size of two, the independent fixture uses
three root SELECTs and three owner SELECTs. The first two rows are written
before the second root read. An exact multiple needs no final empty root read;
no owner read follows an empty input. Integer owner keys deduplicate, and
`findPks()` splits more than 900 unique keys into its existing bounded parameter
chunks. These query counts assume the example's mappings and no listeners or
eager relationships that issue their own SQL.

### Authorization, consistency, and output failures

1. **Authorization:** pass the tenant authorized by the application, rather
   than trusting a request's tenant ID. `findPks()` is not an authorization API.
   Here its keys come from authorized roots and refer to shared labels. If
   related records need tenant or visibility restrictions, use an authorized
   related query or configure the required Doctrine filters on the dedicated
   manager. A fresh manager does not inherit enabled filters or parameters
   from the caller's default manager. Root authorization and related access
   must both be correct before adoption.
2. **Concurrent changes:** the default loop reads separate statements, not one
   fixed snapshot. A later insert with a greater ID can appear; an insert
   behind the cursor cannot. Deletes or authorization/filter changes before
   selection can remove rows. Moving an already emitted ID ahead of the cursor
   can repeat it, which is why IDs must remain immutable. Labels and owners can
   change between root and related reads. Even an initially empty/partial last
   read can be followed by a later insert that this export never sees.
3. **Snapshots and finite membership:** choose the required consistency before
   adapting the example. A transaction with suitable database isolation on the
   dedicated read connection can provide a consistent database snapshot; check
   the engine and operational cost of a long transaction. A captured maximum
   ID, reapplied as an upper bound on every root query, can prevent following
   newly allocated higher IDs but does not freeze updates, deletes, or filter
   membership. Neither option is implemented implicitly here. The cursor
   establishes ordering, not snapshot consistency or an application-wide
   exactly-once guarantee.
4. **Failures and publication:** missing required owners, failed or incomplete
   output writes, and failed final flushes throw `RuntimeException`. Database
   and factory failures keep their existing exception boundaries. No failed
   output write is retried. The destination can contain a partial header or
   partial data row after failure. Log/report the exception at the existing
   application boundary, and discard incomplete output. For downloads or
   published files, write to an application-owned temporary file and publish
   only after success. Atomic publication, durable checkpoints, resumable
   downloads, and connection-abort handling need their own application policy.

### Supported bounds and unsupported shapes

The returned root batch contains at most `batchSize` models; each SELECT can
hydrate one additional lookahead root. Owner IDs and the owner
lookup are proportional to that batch, and only one serialized CSV row is
buffered by the example. Field sizes still matter: one enormous text value can
consume substantial memory. Test observers retain SQL and CSV only to verify
behavior; do not keep an ever-growing query log or collect all output rows in
the consuming export.

The same approach can use supported to-one fetches when they preserve one row
per root and their related objects remain bounded and are released. This
example tests root-only reads and a separate bounded owner lookup. The public
`batches()` method also supports string/BIGINT keys, descending order, and
supported root-field sorts, as described above. This particular export's model
and lookup declarations remain integer-specific; adapt those contracts together.
Composite keys, mutable ordering, aggregate/grouped reads, and root-multiplying
collection fetches are outside this example's supported traversal.

Fetching complete children with `findByOwnerIds()` bounds the number of owner
keys, not the number of children. One owner may have millions of children, so a
small root batch can still lead to an unbounded child collection. Do not join
or preload such a collection in this example. Use a separately bounded child
query or a report design with explicit child-size limits when needed.

Doctrine's [`toIterable()` restrictions](https://www.doctrine-project.org/projects/doctrine-orm/en/3.8/reference/batch-processing.html)
also matter when considering alternatives: collection-valued fetch joins cannot
be hydrated incrementally that way, and a database client can buffer results
outside PHP's reported memory. This example completes separate bounded SELECTs
instead of opening one unbounded result cursor. A driver can still buffer each
selected batch, and eager mappings/listeners can add work outside these bounds.
PHP output buffering, reverse proxies, and the browser may also delay delivery
or buffer the whole response. Writing early to a stream does not establish
early delivery to a user. Measure process memory and the actual output path,
not just `memory_get_peak_usage()`.

### Adopt and measure in a consuming export

Package fixtures establish ordering, authorization, streaming progress,
resource release, and SQL shape. They do not establish production memory or
query savings. Application adoption is separate work:

1. Identify the current all-entity read, related lazy loads, retained caches,
   and complete CSV-row array. Replace them with an authorized, stable-ID batch
   query, batch-related reads, immediate row writes, and explicit cleanup.
   Preserve the application's columns, formatting, permissions, and errors.
2. Choose the manager/connection ownership, consistent-snapshot requirements,
   child-list limits, cancellation behavior, and partial-file publication
   policy. Reapply all applicable filters on the new manager. Confirm suitable
   indexes and actual query plans for the filtered ascending-ID reads.
3. Compare the same committed dataset, permissions, and output fields before
   and after. Check row count, stable ordering, duplicate/missing IDs, and CSV
   content. Record batch size, data volume, root/related query counts, rows
   hydrated, time to first output row, total duration, peak PHP memory, and peak
   process/container memory. Keep measurement instrumentation bounded too.
4. Repeat at increasing dataset sizes and realistic field/child sizes. Confirm
   memory depends on the selected batch and related data rather than total
   exported rows. Test through the real file/download stack and exercise
   cancellation and output failures before production adoption.

## Look up a primary key

Use the generated repository `findPk()` when the complete lookup is one primary-key value:

```php
$repository = User::getRepository($manager);
$user = $repository->findPk(42); // User|null
```

The generated method delegates directly to Doctrine's inherited `find()` using this repository's manager. An existing key with no managed instance loads from the database. Repeated lookups reuse that manager's instance without another SELECT. A missing row returns `null`; repeated misses still consult the database. Inherited `find()` remains available unchanged.

The input follows the mapped identifier's PHP type. Common declarations are:

| Identifier | `findPk()` parameter |
| --- | --- |
| Integer, SMALLINT, or commonorm TINYINT | `int $id` |
| String or GUID | `string $id` |
| BIGINT | `int\|string $id` |
| Single association-derived identifier | The root identifier's scalar PHP type, including through supported association chains |

The return type is always the concrete nullable entity, such as `?User`. BIGINT numeric strings pass through without casting, including unsigned MySQL values above `PHP_INT_MAX`. Pass the actual scalar value for a derived key, rather than a related model or an identifier array. Normal PHP parameter type checks apply; use a strict PHP caller when scalar coercion must be rejected.

Managed state belongs to the manager, not to a separate repository cache. `findPk()` does not flush pending writes, refresh loaded data, or recheck the database for an already managed instance:

```php
$user = $repository->findPk(42);
if ($user !== null) {
    $user->setName('Pending edit');
    $again = $repository->findPk(42); // Same object, including the unflushed name.
}
```

An assigned-key entity that has been persisted but not flushed can also be returned before its row is inserted. A filtered query still evaluates its predicates against database rows, then reuses any matching managed object without refreshing its unflushed values. Clearing the manager releases managed instances and pending work; a subsequent lookup queries again. Explicitly injected managers keep separate objects and repositories. Replacing the project's manager affects new default lookups; retained repositories continue using their original manager. See [manager lifecycle](#manager-lifecycle).

`findPk()` has no tenant, authorization, state, or date predicates. Keep those restrictions in a filtered query:

```php
$user = $repository->query()
    ->filterById($userId)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->findOne();
```

Do not replace that query with `findPk($userId)` when the deletion restriction is required. No query method is silently rewritten to use this lookup.

Composite-key models do not receive `findPk()`, including models with one generated component or an association as part of a composite key. Use inherited `find()` with the complete Doctrine identifier, or a query filtering every key component. Updating the package requires `vendor/bin/commonorm build` followed by `vendor/bin/commonorm build --check` to refresh and verify existing bases. Rebuilding preserves concrete entity, query, and repository files; review any application method already named `findPk()` for compatibility with the generated signature.

## Batch primary-key lookups

Use generated repository `findPks()` when several complete primary keys are known.
It returns a `PrimaryKeyLookup<TKey, Model>` with the request, found entities, and
explicit missing identifiers. A plain entity list cannot tell whether an absent
key was requested at all.

For an integer-key `User`, assuming rows 10 and 30 exist and row 20 does not:

```php
$repository = User::getRepository($manager);
$lookup = $repository->findPks([30, 20, 10, 30]);

$requestedIds = $lookup->getRequestedIds(); // [30, 20, 10]
$users = $lookup->getResults();             // [User for 30, User for 10]
$missingIds = $lookup->getMissingIds();     // [20]
$user = $lookup->get(30);                   // User
$absent = $lookup->get(20);                 // null: requested and missing

try {
    $lookup->get(40);
} catch (\InvalidArgumentException $exception) {
    // 40 was not requested. It has no known membership in this lookup.
}
```

The generated PHPDoc supplies the concrete entity and key types, for example
`PrimaryKeyLookup<int, User>`. The shared result follows the same generic typing
pattern as `Page<User>`. `get()` has the native return type `?EntityInterface`;
the generic PHPDoc narrows it to `User|null` for IDEs and static analysis.

1. **Order and duplicates:** input must be a PHP list. Deduplication precedes SQL.
   Requested IDs, found entities, and missing IDs follow first-request order.
   Output IDs retain the first supplied PHP type and spelling. Results omit
   missing keys rather than inserting null placeholders.
2. **Types:** integer, SMALLINT, and commonorm TINYINT keys require PHP `int`
   elements. String, text, ASCII-string, and GUID keys require PHP `string`
   elements. BIGINT accepts `int|string` elements in the same batch. It normalizes
   decimal signs and leading zeros with string operations: `17`, `'17'`, and
   `'+00017'` identify the same BIGINT. `'00017'` and `'17'` remain distinct keys
   for a string column. BIGINT rejects fractions, exponent notation, and
   whitespace. All types reject nulls, booleans, nested arrays, and incompatible
   element types before any SQL.
   These rules apply to `get()` as well.
3. **Large numbers:** BIGINT bindings use decimal strings, including unsigned
   MySQL values beyond `PHP_INT_MAX`. Internal lookup-map keys encode normalized
   scalars; PHP's automatic conversion of numeric array keys cannot merge text
   identities or truncate large values.
4. **Supported shapes:** a single association-derived key accepts the root
   scalar type, including supported derived chains. Scalar identifier projections
   correlate results without per-row parent reads. Composite keys, ordinal-enum
   keys, and other types such as decimal, boolean, floating-point, and date keys
   explicitly throw `LogicException` from `findPks()`, including for empty input.
   Use inherited `find()` with the complete identifier for those models. No
   partial-key batch matching is provided.
5. **Query bounds:** a supported empty batch executes no SQL. Each nonempty chunk
   contains at most **900 unique identifier parameters** after array expansion.
   Each chunk uses one entity SELECT. A partially matched text/GUID chunk can
   require one additional scalar SELECT over its unresolved keys, also bounded
   to 900 parameters. All-missing and all-found chunks need no extra check.
   Doctrine eager loading and application lifecycle listeners can issue their
   own queries; these counts describe the batch selection itself.
6. **String collations:** supply the stored spelling of a text/GUID identifier.
   MySQL collations can match case, accent, or trailing-space variants that are
   different PHP strings. A matched variant raises `InvalidArgumentException`,
   even when the canonical spelling is also requested or lies in another chunk.
   It never becomes a false known miss. A variant that the database does not
   match is an ordinary missing key. SQLite and MySQL can therefore differ for
   noncanonical input while retaining exact result identity.

Every result accessor reads completed in-memory membership and executes no SQL.
Membership and returned list structure cannot be changed through the result;
entity objects themselves remain managed and mutable. A batch may requery an
already managed hit and returns that same object with its unflushed field values.
It neither flushes pending work nor refreshes managed entities. Its membership
comes from database rows, so an assigned-key insert that has only been persisted
remains missing until flushed. This differs from `findPk()`'s identity-map lookup.
Mapped Doctrine ORM filters still apply; predicates added to an independent
`query()` do not apply to `findPks()`. Keep authorization, tenant, state, and date
restrictions in their existing filtered queries.

Known absence is fixed for that result. A later insert requires a new
`findPks()` call; calling `get()` on the old result still returns null. Chunks
are separate database reads, so a batch does not promise one atomic database
snapshot. There is no global, repository, or manager-level negative cache.
Keep the result within its request/job and discard it when replacing the manager.
An explicitly retained old result still holds its original membership and object
references, which may now be detached.

After updating commonorm, run `vendor/bin/commonorm build` and
`vendor/bin/commonorm build --check`. Review any handwritten method already named
`findPks()` against the generated signature. Rebuilding preserves concrete files;
adding these PHP methods alone needs no database migration.

## Batch child lookups

Each generated owning relationship provides a repository method that fetches
children for several complete owner keys. A `Payment` mapping with a `sale`
association and scalar accessor `saleId` receives `findBySaleIds()`:

```php
$payments = Payment::getRepository($manager)->findBySaleIds([30, 20, 10, 30]);

$requestedIds = $payments->getRequestedIds(); // [30, 20, 10]
$salePayments = $payments->get(30);          // list<Payment>, including every match
$empty = $payments->get(20);                // [] if sale 20 has no matching payments
$emptyIds = $payments->getEmptyIds();       // Requested keys with no matching payments
// $payments->get(40) throws InvalidArgumentException: 40 was never requested.
```

The result is a `ChildLookup<TKey, Payment>`. Native result accessors return PHP
arrays; generic PHPDoc narrows `get()` to `list<Payment>`. Every requested key
receives a complete list, including an empty list. An existing owner without
children and a nonexistent owner both produce `[]`. Use the owner's `findPks()`
separately when owner existence matters. Completeness applies to rows visible
through this manager's enabled Doctrine filters at selection time.

1. **Names and relationship roles:** method names use the generated scalar
   accessor name with `findBy` before it and `s` after it. `ownerId` gives
   `findByOwnerIds()`; a configured `contactId` gives `findByContactIds()`.
   Two associations to the same target remain separate: `owner` and `reviewer`
   produce `findByOwnerIds()` and `findByReviewerIds()`. Null foreign keys are
   not matched because batch owner keys cannot be null.
2. **Input and identity:** input must be a PHP list. The complete request is
   validated and deduplicated before SQL. Requested and empty IDs retain
   first-request order and representation. The [primary-key batch rules](#batch-primary-key-lookups)
   also apply here: integer types require `int`; string, text, ASCII-string, and
   GUID require `string`; BIGINT accepts `int|string` and normalizes decimal
   signs/zeros without truncation. These rules also apply to `get()`.
3. **Supported mappings:** existing owning, single-column many-to-one and
   one-to-one relationships are supported, including derived owner identifiers.
   Owners must have a complete supported single primitive key. Existing
   generation restrictions still reject composite owner relationships and
   unsupported mappings. Where the relationship can be generated, unsupported
   owner types such as ordinal-enum, decimal, boolean, floating-point, and date
   explicitly throw `LogicException` from the batch method, even for empty input.
   Child models may have composite identifiers, including association components.
   Database restrictions still apply; for example, MySQL cannot use a TEXT column
   as an ordinary referenced primary key.
4. **Order and query bounds:** each owner's children follow all child
   primary-key components ascending, in mapping identifier order and using
   database ordering. These methods have no per-owner limit or custom order;
   use an explicitly filtered/ordered query when different behavior is needed.
   Empty supported requests execute no SQL. Each chunk contains at most
   **900 unique owner-key parameters** and uses one entity SELECT. A partially
   matched text/GUID chunk can add one scalar collation check over unresolved
   keys, also bounded to 900 parameters. The parameter budget does not limit
   how many children an owner can have: every match is loaded into memory.
   Eager mappings and lifecycle listeners can execute additional SQL themselves.
5. **Collations:** use the exact stored foreign-key spelling. A case, accent,
   or trailing-space variant that the database matches but PHP considers
   different raises `InvalidArgumentException`, including when the exact spelling
   is also requested or occurs in another chunk. A variant the database does not
   match receives an ordinary empty list. This preserves exact lookup identity
   across SQLite and MySQL collation differences.

Fetch each independent child type separately. For example, assuming the named
associations exist in these models' XML:

```php
// Supply owner keys from the application's authorized selection.
$payments = Payment::getRepository($manager)->findBySaleIds($saleIds);
$fields = FieldValue::getRepository($manager)->findByContactIds($contactIds);
$emails = ContactEmail::getRepository($manager)->findByContactIds($contactIds);
$phones = ContactPhone::getRepository($manager)->findByContactIds($contactIds);

foreach ($contactIds as $contactId) {
    $contactFields = $fields->get($contactId);
    $contactEmails = $emails->get($contactId);
    $contactPhones = $phones->get($contactId);
    // Apply application defaults and presentation rules here.
}
```

Query counts grow with bounded owner chunks per child type. Independent
collections are not joined together, so their row counts do not multiply each
other. Loading child entities does **not** initialize an owner's Doctrine
collection. Read the explicit batch lists. Generated inverse collections remain
unsupported; existing handwritten collection access can still execute SQL.
Reading a result list executes no SQL, but accessing a lazy relationship on an
entity in that list can perform its normal Doctrine read.

Membership and list structure stay fixed in the result, while child entities
remain managed and mutable. Grouping uses the selected stored foreign key,
so an unflushed change to a child's owner does not move that object between
batch lists. The batch does not flush or refresh; pending inserts are absent,
and managed child edits remain visible on the returned objects. Later inserts,
deletes, reassignments, or filter changes require a new batch. Chunks are separate
reads and do not promise one atomic database snapshot. There is no global,
repository, or manager-level empty-list cache. Discard results at request/job
boundaries; retained old results still hold their original, possibly detached,
object references.

Independent `query()` predicates do not apply to repository batches. Keep
authorization, tenant, state, date, balance calculations, and unsaved default
models in application operations that already own those rules. Passing an owner
key does not authorize access to its children.

After updating commonorm, run `vendor/bin/commonorm build` and
`vendor/bin/commonorm build --check`. Review handwritten repository methods
matching the generated `findBy...Ids()` names before loading rebuilt classes.
Concrete files are preserved. Adding this PHP API alone requires no database
migration.

## Comparisons and values

Equality is the default. Pass the generated comparison enum to change it:

```php
$exact = UserQuery::create($manager)->filterByName('Ada')->find();
$laterIds = UserQuery::create($manager)
    ->filterById(100, Comparison::GREATER_EQUAL)
    ->find();
$selected = UserQuery::create($manager)
    ->filterById([10, 20, 30], Comparison::IN)
    ->find();
```

| Comparison | Meaning | Expected value |
| --- | --- | --- |
| `EQUAL` | `=`; `IS NULL` for a null value | Scalar or null |
| `NOT_EQUAL` | `<>`; `IS NOT NULL` for a null value | Scalar or null |
| `GREATER_THAN`, `GREATER_EQUAL` | `>`, `>=` | Compatible non-null scalar |
| `LESS_THAN`, `LESS_EQUAL` | `<`, `<=` | Compatible non-null scalar |
| `LIKE`, `NOT_LIKE` | SQL pattern comparison | String pattern |
| `IN`, `NOT_IN` | Membership or exclusion | Homogeneous list of compatible non-null values |
| `ISNULL`, `ISNOTNULL` | Explicit null checks | Null |

These value rules describe scalar columns. JSON and simple-array fields accept array column values and should not be treated as scalar membership lists.

Values are bound through Doctrine. They are not inserted into SQL strings. Generated signatures and list validation reject incompatible values. Scalar columns require `IN` or `NOT_IN` when given a list; associative arrays and lists containing null or mixed value types are rejected.

Standard integer and text membership lists use one typed Doctrine array parameter. This avoids repeated scans of the parameter collection when a search returns thousands of IDs. BIGINT lists retain string binding so values outside PHP's integer range are not truncated. Dates, ordinal enums, and other types requiring conversion retain individual typed bindings. Empty lists do not add parameters.

Each filter validates the complete operand before adding any bindings or conditions. A rejected list leaves existing predicates, bindings, parameter numbering, and named-group parameter ownership intact. BIGINT filters accept individual `int|string` values, but one membership list must still use a single PHP type: `[1, '2']` is rejected; `[1, 2]` and `['1', '2']` are valid.

For a generated model whose `id` maps to BIGINT:

```php
$query = User::getRepository($manager)->query()->filterByName('Existing predicate');

try {
    $query->filterById([1, '2'], Comparison::IN);
} catch (\InvalidArgumentException $exception) {
    // Keep the existing name predicate. The rejected filter added no parameters or conditions.
}

$existing = $query->find();
$total = $query->count();
$selected = clone $query;
$matchingIds = $selected->filterById([1, 2], Comparison::IN)->find();
```

The same guarantee applies to `NOT_IN`. Cloning and adding valid filters remain usable after rejection. This is the boundary of one filter call: it does not undo an earlier explicit `beginOrGroup()` that opened or replaced a named group. A valid term already in an active group survives a later rejected operand. Finish the group before executing or cloning, or complete an empty replacement to clear it, following the [group rules](#or-groups-in-concrete-queries).

Empty `IN` matches no rows. Empty `NOT_IN` adds a true condition, which makes an enclosing OR group true as well. Ordinary SQL null rules still apply to a nonempty `NOT_IN`: it does not include null-valued rows automatically.

Null checks on the optional phone field:

```php
$withoutPhone = UserQuery::create($manager)->filterByPhone(null)->find();
$withPhone = UserQuery::create($manager)
    ->filterByPhone(null, Comparison::ISNOTNULL)
    ->find();
```

Passing null with `NOT_EQUAL` also means `IS NOT NULL`. Passing null with a range or pattern comparison is rejected.

`LIKE` and `NOT_LIKE` require string patterns. Numeric values such as `filterById(1, Comparison::LIKE)` are rejected before binding even when that generated BIGINT filter accepts integers for other comparisons. Numeric strings such as `'1'` remain strings and are valid patterns. Null, boolean, floating-point, and array operands are not string patterns; generated parameter types may reject an incompatible argument before shared comparison validation runs.

Valid string patterns retain their pattern meaning:

```php
$matching = UserQuery::create($manager)
    ->filterByName('%Ada%', Comparison::LIKE)
    ->find();
```

`%` matches any sequence and `_` matches one character. Binding prevents values from becoming SQL syntax; it does not escape these pattern characters. If a search requires literal `%` or `_`, implement and test escaping for the chosen database in a named application method. Case and accent matching follow the database's collation and operator behavior; SQLite and MySQL can differ.

Use generated public label constants for ordinal enum fields:

```php
$active = UserQuery::create($manager)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->find();
```

`IS_DELETED_FALSE` is a public value. `COL_IS_DELETED` identifies a physical column and is not a value. Do not pass stored numeric ordinals instead of labels; Doctrine's type conversion owns that boundary.

Date filters accept `DateTimeImmutable` for the supported immutable date/time mappings:

```php
$cutoff = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
$recent = UserQuery::create($manager)
    ->filterByCreated($cutoff, Comparison::GREATER_EQUAL)
    ->find();
```

Choose timezone handling in the application and format dates at the output boundary.

## AND filters

Filters outside an OR group combine with AND:

```php
$users = UserQuery::create($manager)
    ->filterByName('Ada')
    ->filterByEmail('%@example.test', Comparison::LIKE)
    ->find();
```

This expresses `name = :name AND email LIKE :email`. The placeholder names here explain the logic; commonorm generates its own binding names. Repeating an ordinary filter adds another AND condition rather than replacing the earlier filter.

## OR groups in concrete queries

Add application search methods to `src/Database/query/UserQuery.php`. The group methods are protected and are used inside that concrete class. Preserve any other methods already in the file:

```php
namespace App\Database\query;

use App\Database\Comparison;
use App\Database\query\base\UserQueryBase;

/** Application searches composed from the generated User filters. */
class UserQuery extends UserQueryBase
{
    /** Match name or email with a LIKE pattern, or clear this search when empty.
     * @param string $search Search text; percent and underscore retain LIKE wildcard meaning.
     * @return static This query with the named search group replaced.
     * @throws \LogicException If another OR group is already open.
     * @throws \InvalidArgumentException If a generated filter rejects its comparison.
     */
    public function filterBySearch(string $search): static
    {
        $this->beginOrGroup('search');
        if ($search !== '') {
            $this->filterByName('%'.$search.'%', Comparison::LIKE)
                ->filterByEmail('%'.$search.'%', Comparison::LIKE);
        }
        $this->endOrGroup();

        return $this;
    }
}
```

Callers keep a named, typed API:

```php
$users = UserQuery::create($manager)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->filterBySearch('Ada')
    ->orderById()
    ->find();
```

The logic is `is_deleted = :deleted AND (name LIKE :name OR email LIKE :email)`. The deletion label is converted to its stored ordinal when bound.

The group name belongs to the concrete application's search method. Opening the same name replaces its previous conditions and removes its old bindings. Different group names combine with AND, allowing shapes such as `A AND (B OR C) AND (D OR E)`.

With the method above:

```php
$query = UserQuery::create($manager)
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->filterBySearch('Ada');

$query->filterBySearch('Bob'); // Replace only the search group.
$query->filterBySearch('');    // Clear that group; keep the deletion filter.
```

An empty group adds no condition. Named groups cannot be opened inside each other. Starting a second group before closing the first throws `LogicException`. Executing or cloning a query with an unfinished group also throws. For `(A AND B) OR (C AND D)`, use completed Doctrine expressions through the [compound-condition helpers](#compound-dql-conditions). There is no public `_or()` or callback group builder.

## Ordering and results

Ordering methods add terms in call order:

```php
$users = UserQuery::create($manager)
    ->orderByName(SortDirection::ASC)
    ->orderById(SortDirection::DESC)
    ->find();
```

The default direction is `ASC`. The ID term provides a stable tie-breaker for equal names. Subsequent ordering calls append; they do not clear previous ordering. Select allowed sort fields through named methods rather than inserting request-supplied field names or SQL into the query.

| Method | Result and behavior |
| --- | --- |
| `find()` | A `list<User>`, possibly empty; respects an explicit limit |
| `findOne()` | First `User` or null; applies a one-row limit on a clone |
| `requireOne()` | First matching `User`; throws `UnexpectedValueException` when none match |
| `exists()` | Boolean from one scalar SELECT, limited to one row; loads no entities |
| `count()` | Database count of distinct root identities, ignoring ordering, offset, and limit on a clone |
| `paginate($page, $pageSize)` | A typed `Page<User>` with results and total count |
| `delete()` | Number of matching root models removed through Doctrine, followed by one flush |
| `deleteBulk()` | Actual root rows deleted from an explicit bounded identifier window, without loading entities or flushing |

`requireOne()` does not assert that exactly one row matches. Use ordering when the choice of first row matters. Query construction and filter chaining do not fetch results; execution methods can surface Doctrine/database errors.

Use `exists()` when only presence matters:

```php
$hasUser = UserQuery::create($manager)->filterByEmail($email)->exists();
```

It selects only scalar identifier columns, including all components of a composite key or the foreign key of an association-based identifier. It retains filters, joins, typed bindings, and completed named groups. Fetch joins do not load related entities during this check. No entity becomes managed and no `postLoad` event runs.

Like `findOne()`, `exists()` applies its own one-row limit even when the source has `limit(0)`. It retains an offset set by a concrete query. With ordinary joins, that offset skips SQL rows; `distinct()` skips distinct root rows, and `withCollectionPagination()` skips distinct root identifiers. The check executes directly without the collection paginator. Ordering is omitted on the execution clone because changing row order cannot affect whether any row remains after the offset. The source query's ordering, offset, limit, selections, and bindings stay unchanged. An unfinished named group raises the existing `LogicException` before SQL executes.

`count()` uses Doctrine's database count through `OffsetPaginator`. Ordinary queries selecting one root entity with one scalar primary key use a direct `COUNT(*)` when there are no joins, grouping, inheritance, custom selections, indexing, query hints, or collection-pagination requirements. For example, a filtered contact count becomes SQL equivalent to `SELECT COUNT(*) FROM contacts WHERE state <> ?`. Other shapes retain Doctrine's count output walker, including composite and association-based identifiers. Both paths return one scalar count without loading entities or transferring a list of identifiers to PHP. This simplifies eligible SQL; the actual performance benefit depends on the database execution plan and matching row count. Complete identifiers remain distinct: `(17, 1)`, `(17, 2)`, and `(22, 1)` count as three models, even when a join repeats their rows. Filters, typed bindings, completed named groups, and joins remain effective. Ordering, offset, and limit (including `limit(0)`) are ignored only on the execution clone; the source query and its bindings remain unchanged. Custom queries with `GROUP BY`/`HAVING` use Doctrine's count of matching result groups.

This count support does not change composite-root collection pagination. Its limited entity-loading path still requires a single-column root identifier, as described below.

## Aggregate reports

Apply existing entity filters before `aggregate()`. The generated report builder has explicit
grouping, SUM/AVG/MIN/MAX/count, HAVING, and ordering methods. `findAs()` returns application-owned
typed report objects from one scalar SELECT, without loading entities or changing the source
query. Source bounds do not restrict aggregate input; report bounds restrict completed groups.

See [aggregate reports](AGGREGATES.md) for a payment/customer schema, a handwritten CommonORM
example, the generated API, typed DTO construction, empty/null behavior, join restrictions, and
database precision limits. Existing entity `count()` and pagination semantics remain unchanged.

## Pagination, limits, and clones

```php
$query = UserQuery::create($manager)->orderByName()->orderById();
$page = $query->paginate(2, 25);

$users = $page->getResults();
$pageNumber = $page->getPage();
$total = $page->getTotal();
$lastPage = $page->getLastPage();
$links = $page->getLinks(); // Up to five page numbers for navigation.

$allUsers = $query->find(); // Pagination did not add a limit to this query.
```

Page numbers start at one, and page size must be positive. Pagination counts matches and fetches the requested page as separate operations. It returns fetched results, not a deferred query. Reading the page's getters issues no SQL. `getLastPage()` returns zero for an empty result set. A page beyond the available results can be empty while retaining the matching total.

`getLinks()` returns a centered window of up to five available page numbers, shifting the window near the first and last pages. Pass another positive maximum, such as `getLinks(3)`, to change its width. Empty results have no links.

For an existing endpoint that relies on Propel's page boundaries, select that policy explicitly:

```php
use rizwanjiwan\commonorm\Query\PaginationMode;

$lastAvailable = $query->paginate(999, 25, PaginationMode::PROPEL);
$all = $query->paginate(0, 25, PaginationMode::PROPEL);
```

| Boundary | Default `STRICT` | Explicit `PROPEL` |
| --- | --- | --- |
| Page zero | Reject | Fetch all matches; page/last page are zero; no links |
| Negative page | Reject | Fetch the first window; retain the negative page number |
| Beyond last page | Empty page at the requested number | Clamp to the last available page |
| No matches | Requested positive page; last page zero | Page and last page zero for a positive request |
| Page size zero or negative | Reject | Reject |

Choose the policy when translating a frontend request. The library does not silently change existing strict callers. Neither policy changes the original query's limit.

Use `limit($maximum)` to limit `find()`, and `limit(null)` to clear that limit. Negative limits are rejected. `count()` ignores a prior limit, `findOne()` and `exists()` use their own one-row limit, and `paginate()` uses its requested page size. These methods preserve the original query's limit. An unlimited `find()` loads all matches; it is not a streaming or batching API.

Query objects are mutable. Clone a completed query when deriving independent searches:

```php
$base = UserQuery::create($manager)->filterByIsDeleted(User::IS_DELETED_FALSE);

$adaQuery = clone $base;
$ada = $adaQuery->filterBySearch('Ada')->find();

$bobQuery = clone $base;
$bob = $bobQuery->filterBySearch('Bob')->find();
```

The builder, bindings, and group expressions are copied. The manager and its managed entities remain shared; a query clone does not create a new transaction or identity map. A normal assignment such as `$other = $base` keeps the same query object.

## Relationships and joins

Assume `Post.user` owns a single-column foreign key to `User.id`. Add these imports for the example:

```php
use App\Database\query\PostQuery;

$user = UserQuery::create($manager)->filterById(10)->requireOne();
// Apply this application's authorization checks before using the user as an owner.

$posts = PostQuery::create($manager)
    ->filterByUser($user)
    ->joinUser(true)
    ->orderById()
    ->find();
```

`filterByUser($user)` uses the model's identifier; a non-null model with no identifier is rejected. `filterByUserId($id)` filters the same relationship through its scalar identifier. `filterByUser(null)` performs a null relationship check. Neither form supplies application authorization or proves that an arbitrary identifier exists.

`joinUser()` creates a LEFT JOIN when no join exists. `joinUser(true)` also selects the related
entity so accessing it need not cause one additional read per result. Use the generated project
`JoinType` enum for an explicit type, such as `joinUser(fetch: true, type: JoinType::INNER)`.
Repeated calls reuse compatible joins and select fetched targets once. An omitted type retains
an existing join's type. Conflicting explicit types or aliases fail before changing that join.

For typed target filters and nested traversal, use `useUserQuery()`, select `asExists()`,
`asNotExists()`, `asInnerJoin()`, or `asLeftJoin()` before adding filters, and close with `end()`.
Join modes optionally take `fetch: true`. The target scope inherits the concrete UserQuery and
its generated methods; execute the retained Post query. See [relationship scopes](RELATIONSHIPS.md)
for owner/team examples, conditional ON predicates, aliases, fetch ancestry, and upgrade names.
Inverse collections remain unsupported. For inverse existence, use `UserQuery::usePostQuery()`.

### Joins that multiply root rows

A custom join can return several SQL rows for one model. A SQL limit of 25 can then hydrate fewer than 25 models. For a query that selects only root models, `distinct()` asks SQL to remove duplicate selected rows before limiting. `distinct(false)` clears that setting.

When a custom query fetches a collection or otherwise needs a window of root identifiers, enable Doctrine's collection pagination:

```php
// withMatchingPosts() is an application-owned method that adds the required mapped join.
$query = UserQuery::create($manager)->withMatchingPosts()->orderById();
$page = $query->withCollectionPagination()->paginate(1, 25);
$export = $query->find(); // Still unlimited; roots are hydrated once each.
```

`withCollectionPagination()` uses Doctrine ORM's `OffsetPaginator` and `Window` for limited entity reads, including `findOne()`, and its root count for pagination. `exists()` instead uses one scalar SELECT over distinct root identifiers and never invokes that paginator. A concrete query may set the protected `$joinsCollection` flag when adding a known multiplying join. `withCollectionPagination(false)` restores direct SQL limits. Collection pagination can require additional identifier-selection SQL. Its entity-loading path requires a single-column root identifier; Doctrine's collection paginator does not support composite roots. For composite roots, prefer `distinct()` with a root-only selection or write a specialized repository query. Ordering by child values can be ambiguous; define and test the intended root order in the application.

## Related-record EXISTS and NOT EXISTS

Use a child scope when the question is whether a matching related row exists. For example, if
`Communication` has a mapped owning `file` association, generation adds
`FileQuery::useCommunicationQuery()`. `File` needs no inverse communication collection.
This scope filters files by their communications. For the owning-side communication-to-file
relationship, use `filterByFile()`, `filterByFileId()`, `joinFile()`, or the owning
`useFileQuery()` scope. Owning scopes provide both existence and join modes; the inverse child
scopes described here retain their existence-only capability.

```php
$files = FileQuery::create($manager)->filterByTenantId($authorizedTenantId);

$files->useCommunicationQuery()
    ->asExists()
    ->filterByType(Communication::TYPE_EMAIL)
    ->filterByCreated($cutoff, Comparison::LESS_THAN)
    ->end();

$page = $files->orderById()->paginate(1, 10);
```

The example assumes those fields and enum labels exist in the application's mappings. Both
restrictions apply to **one communication**. A recent Email and an old Sms on the same file do
not satisfy the search. Several matching communications still yield one file. This adds a
correlated Doctrine subquery, not a root collection join, and loads no child entities.

The returned type is a generated `query\child\CommunicationChildQuery`, extending the concrete
`query\CommunicationQuery`. It inherits generated filters and application query methods. Ordinary
`CommunicationQuery` objects do not gain the related-only public methods:

| Method on the returned child | Behavior |
| --- | --- |
| `asExists(): static` | Select EXISTS: require at least one matching child |
| `asNotExists(): static` | Select NOT EXISTS: require no matching child, including an empty child set |
| `end(): void` | Capture the completed predicate and its typed bindings on the parent |

Choose a mode explicitly before `end()`. Mode selection can precede or follow filters; the last
selection wins. These methods execute no SQL. Continue with the retained parent after `end()`;
it returns void. The existing root `exists(): bool` still executes one scalar SELECT.

Child scopes can nest; finish the innermost scope first. Each parent waits for its open child
before accepting more filters, group changes, or another child. Executing or cloning an unfinished
parent, executing/cloning a child, closing twice, and changing a closed child throw `LogicException`.
A missing mode can be corrected on the same open scope before calling `end()` again.

Child predicates reject limits, offsets, ordering, fetch selections, DISTINCT, collection
pagination, `GROUP BY`, `HAVING`, `INDEX BY`, and query hints at `end()`. Rejection executes no SQL
and does not attach the child predicate or transfer its bindings to the parent. Correct the child
shape before retrying `end()`; its parent remains blocked while that child is open.
These query features cannot be carried into this EXISTS contract without changing or discarding
their meaning. Normal nonfetch joins remain available inside the child. An unrestricted child scope
means any related row for EXISTS, or no related rows for NOT EXISTS. A nullable, unassociated child
cannot match an unrelated parent.
An empty child `IN` list matches no children; NOT EXISTS over that scope therefore includes every
otherwise matching parent.

### Replaceable searches and custom child methods

A completed child predicate belongs to the parent's current named OR group, or to its ordinary
AND conditions when no group is open. Open and close that parent group around the complete child
scope. For example, a concrete `FileQuery` can combine a core-column search with an email search:

```php
/** Match a core-column pattern or an older email; replace this complete search on each call.
 * @param string $pattern Complete LIKE pattern validated by the application.
 * @param DateTimeImmutable $cutoff Exclusive email creation cutoff.
 * @return static This query with the named search replaced.
 * @throws \LogicException If another group or child scope is unfinished.
 * @throws \InvalidArgumentException If a generated comparison is invalid.
 */
public function filterByCoreOrInactiveEmail(string $pattern, DateTimeImmutable $cutoff): static
{
    $this->beginOrGroup('core_or_inactive_email');
    $this->filterByName($pattern, Comparison::LIKE);
    $this->useCommunicationQuery()->asExists()
        ->filterByType(Communication::TYPE_EMAIL)
        ->filterByCreated($cutoff, Comparison::LESS_THAN)
        ->end();
    $this->endOrGroup();
    return $this;
}
```

Use the application's normal imports for `DateTimeImmutable`, `Comparison`, and `Communication`.
Ordinary root filters work before or after this complete method. Replacing or clearing the named
group removes all of its child bindings while retaining unrelated conditions and parameters.
Completed parent clones have independent parameter objects and named groups. Retained closed
child builders cannot change the captured predicate. Mapped enum and immutable date conversions
remain attached to each imported parameter.

Timestamp precision follows the mapped type: `commonorm_timestamp` retains SQLite microseconds
and uses whole-second MySQL TIMESTAMP values. Related predicates do not change that storage contract.

Custom query methods reused inside a child must use protected `$this->rootAlias` for root DQL
expressions, such as `$this->rootAlias.'.created'`. Hardcoded `e` refers to the outer root and can
match the wrong scope. Generated joins retain `related_<association>` on ordinary queries and
use `<child-root>_related_<association>` inside child scopes. Use those assigned aliases for custom
joined expressions. Keep expressions developer-owned and caller values parameter-bound through
`addFilter()` or `bindValue()`/`appendCondition()`. Child query constructors must leave a fresh
query; apply restrictions through methods after `use...Query()`.

For example, put this method on the concrete `CommunicationQuery` when `created` is mapped as
`commonorm_timestamp`. It works on an ordinary communication query and on the generated child
subtype because it uses the current root alias:

```php
/** Restrict creation time on the current query root, including inside a related child scope.
 * @param DateTimeImmutable $cutoff Exclusive creation cutoff.
 * @return static This query with an additional age restriction.
 * @throws \InvalidArgumentException If the comparison is invalid.
 * @throws \LogicException If a child is closed or another child scope is unfinished.
 */
public function filterByOlderThan(DateTimeImmutable $cutoff): static
{
    $this->addFilter($this->rootAlias.'.created', $cutoff, Comparison::LESS_THAN, 'commonorm_timestamp');
    return $this;
}
```

Use the application's imports for `DateTimeImmutable` and its generated `Comparison` enum. After
opening a child, `->asExists()->filterByOlderThan($cutoff)->end()` captures this restriction on
the retained parent. Reusing the closed child for reads, writes, or cloning throws `LogicException`
before SQL, just as it does while the child is open.

### Relationship names, regeneration, and query cost

If one child type has several associations to the same parent type, generation adds the association
to each name: for example, `useCommunicationViaSourceFileQuery()` and
`useCommunicationViaDestinationFileQuery()`. There is no ambiguous `useCommunicationQuery()` for
that pair. A generated method-name collision fails the build before files are written.

Run `vendor/bin/commonorm build` and `vendor/bin/commonorm build --check` after upgrading. The
`query/child/` files are generated and replaced; concrete query files remain application-owned.
Concrete queries must remain extendable, preserve the normal manager constructor contract, and
avoid conflicting `asExists()`, `asNotExists()`, or `end()` definitions. Existing owning,
single-column relationships are supported, including association-derived parent identifiers and
composite child identifiers. Composite parent foreign keys remain outside the supported mapping
contract. No database migration is required solely to generate this PHP API.

EXISTS predicates do not enable collection pagination or require DISTINCT. An ordinary supported
nonempty page uses a count SELECT followed by a row SELECT, even with several matching children.
Existing count/pagination limits still apply to other query shapes. Actual MySQL timing depends
on indexes, data, and the execution plan; package query-count fixtures are not production timings.

## Deleting query results

```php
$removed = UserQuery::create($manager)
    ->filterByEmail('obsolete@example.test')
    ->delete();
```

This selects matching roots using the query's filters and limit, calls Doctrine `remove()` for each, and flushes once. It returns the number of selected roots, excluding additional rows removed by mapped cascades. ORM lifecycle listeners, mapped removal cascades, and database foreign-key restrictions remain active. It loads the matching entities and is intended for bounded cleanup; design explicit batches for large datasets. Use `withCollectionPagination()` for a limited deletion whose joins multiply roots.

The flush also writes other pending changes in the same manager. A failure propagates without automatic retry. Database cascades do not invoke ORM hooks on children that the ORM did not load. Port application cleanup and side effects deliberately; an old Propel hook is not transferred by importing XML.

### Bounded bulk deletion

Use `deleteBulk()` for cleanup that can bypass ORM behavior. An ordinary batch of up to 500 single-column identifiers executes one identifier SELECT and one set-based DELETE, excluding transaction commands. It never selects payload columns or hydrates entities, including related entities requested by fetch joins.

Use a dedicated empty manager and close it after cleanup. Pass the current connection when the caller owns a transaction:

```php
// $project and $manager belong to this application's existing bootstrap.
$cleanupManager = $project->createManager($manager->getConnection());
try {
    $removed = UserQuery::create($cleanupManager)
        ->filterByEmail('%@obsolete.example', Comparison::LIKE)
        ->orderById()
        ->limit(500)
        ->deleteBulk();
} finally {
    $cleanupManager->close();
}
```

1. An explicit nonnegative `limit()` is required; a concrete query's offset must also be nonnegative. `limit(0)` returns zero without SQL or transaction commands after validating the query shape. No matches require one SELECT and no DELETE. The source query's filters, bindings, ordering, offset, limit, and fetch selections remain unchanged.
2. Root field ordering is retained. Missing identifier sort fields are appended ascending to resolve ties. With no ordering, the complete identifier is ordered ascending. A concrete query's offset skips matching roots before the bounded window. This defines a repeatable order for unchanged data; concurrent inserts, updates, or removals can change later batches.
3. Supported roots have scalar single-column or composite identifiers and no inheritance. All components of a composite identifier remain paired in deletion predicates. Mapped owning to-one joins, including fetched joins and chains of those joins, remain in the identifier SELECT. These joins retain one row per root, so `distinct()` is redundant on that SELECT. Root scalar ordering and generated foreign-key ordering such as `orderByOwnerId()` are supported.
4. Association-based identifiers, arbitrary or collection joins, multiple roots, grouping/having, aggregate or custom scalar selections, `INDEX BY`, query hints, and ordering by joined fields or expressions are rejected with `LogicException` before any SQL. Use a separate reviewed repository operation for those shapes. `withCollectionPagination()` does not expand bulk join support.
5. Deletes use at most **900 identifier parameters per statement**, a conservative budget below SQLite's legacy 999-variable limit. A one-column key fits 900 roots per DELETE; a two-column key fits 450. Larger requested windows use one SELECT followed by the needed DELETE chunks. Selection bindings retain their normal database limits; this budget does not split large filter operands.
6. The return is the sum of actual root rows deleted, excluding database cascades. A concurrent removal between selection and deletion can reduce the count below the selected count. Selection does not lock the roots or recheck every original filter during deletion; the DELETE targets the selected identifiers. Plan cleanup around data that is safe to remove under that policy.

Bulk deletion bypasses ORM `postLoad`, removal events/callbacks, ORM removal cascades, and implicit optimistic-version checks. Explicit version filters still apply to selection. Database foreign keys and database cascades remain enabled. Use `delete()` when application hooks, ORM cascades, or version checks are required.

By default, `deleteBulk()` rejects a manager with existing managed objects, pending inserts, or other scheduled work. It never calls `flush()`, `clear()`, or `detach()`. If the caller deliberately accepts stale objects, use the explicit option:

```php
$removed = UserQuery::create($manager)
    ->filterByEmail('obsolete@example.test')
    ->limit(1)
    ->deleteBulk(allowStaleManagedState: true);
```

That option preserves all managed objects and pending work. A deleted object can still be returned by the manager's identity map, and a later flush can fail or try to write stale data. The caller must discard or reconcile affected objects before using or flushing that manager again. A dedicated cleanup manager also cannot refresh affected objects already loaded in another manager.

The operation uses its manager's existing connection. If a transaction is already active, bulk deletion neither starts a nested transaction nor commits or rolls back the caller's transaction. On failure, propagate the exception to the existing caller error boundary and roll back there; earlier chunks can remain pending in that transaction. Without an existing transaction, the method owns one transaction around the SELECT and all DELETE chunks and rolls it back on failure. Transaction guarantees depend on the database's transactional table support. Failed writes are never retried automatically.

## Manager lifecycle

Keep one `Project` per configured application. `getDefaultManager()` lazily creates its default and rebinds that default to static query scope on every lookup, including after `Scope::reset()`. Static `Scope::useManager()` changes only that scope. To replace the project's default as well, use:

```php
$replacement = $project->createManager($ownedConnection);
$project->useManager($replacement);
// Both default lookups and static generated queries now use $replacement.
```

`useManager()` requires an open manager configured for this project. It does not close the previous manager, which remains caller-owned. `EntityInterface` requires static `getRepository()`; each generated model narrows its return type to the model's concrete repository. Repositories remain cached by their owning Doctrine manager.

At the start of the next independent worker job:

```php
$manager = $project->beginJob();
// Read fresh entities and repositories here; do not reuse objects from the preceding job.
```

`beginJob()` creates through the configured concrete factory, binds the replacement, and closes the previous identity map. It discards unflushed changes and retains the exact connection and any active caller transaction. If creation fails, the previous default remains available. A first call initializes a manager normally.

After handling a failed flush, `$project->recoverAfterFailure()` replaces a closed default on that same connection. An open default is reused. Recovery never retries the failed operation or repairs a caller's transaction; resolve rollback/transaction ownership in the existing error boundary before new writes. Existing entity and repository references still belong to the old manager and must be discarded.

`$project->reset()` closes and releases its cached manager and clears static scope only when that manager is currently bound. It leaves the connection open. The next default lookup creates from configured connection settings; use `beginJob()` when you need to retain the same connection, especially for in-memory SQLite. `Scope::reset()` only releases the static reference and leaves the project's cached manager open. Neither operation flushes pending changes.

## Custom DQL expressions

DQL is Doctrine's query language: expressions refer to mapped entity properties rather than physical table/column names. The root alias used by commonorm is `e`. A developer-owned expression can participate in existing filters and OR groups through protected `addFilter()`.

For example, add this method to the concrete `UserQuery` above:

```php
/** Compare an email using a lowercased DQL expression and a bound string value.
 * @param string $email Email to compare after lowercasing.
 * @return static This query with an additional condition in the current group or outer AND.
 * @throws \InvalidArgumentException If the comparison or binding value is rejected.
 */
public function filterByEmailCaseInsensitive(string $email): static
{
    $this->addFilter('LOWER('.$this->rootAlias.'.email)', strtolower($email), Comparison::EQUAL, \Doctrine\DBAL\Types\Types::STRING);

    return $this;
}
```

Callers can combine it in either order with generated filters:

```php
$user = UserQuery::create($manager)
    ->filterByEmailCaseInsensitive('ADA@EXAMPLE.TEST')
    ->filterByIsDeleted(User::IS_DELETED_FALSE)
    ->findOne();
```

The expression and binding type belong to the handwritten method. Only values come from callers; never accept a request value as the expression itself. The method uses the inherited condition/binding mechanism, so later filters retain it. This example targets ordinary string email mappings; database case conversion and Unicode behavior still need application-specific validation.

`addFilter()` accepts a comparable DQL expression, a value, a closed comparison enum, and a DBAL type. For a completed predicate or a nested expression tree, use `bindValue()` and `appendCondition()` as described below. A separately composed DQL query can also live in a concrete repository using its existing entity manager. That separate query owns all its predicates and does not inherit filters from a commonorm query object.

## Compound DQL conditions

Two protected helpers let a concrete query compose Doctrine expressions while retaining the generated query's conditions and binding ownership:

| Helper | Contract |
| --- | --- |
| `bindValue($value, $type): string` | Bind a value using a unique placeholder such as `:commonorm_0`; return that placeholder with its leading colon |
| `appendCondition($condition): void` | Add a nonempty DQL string or Doctrine `Andx`, `Orx`, `Comparison`, or `Func` expression to the active named OR group or outer AND |

The binding type can be a registered DBAL type name, a native `Doctrine\DBAL\ParameterType` enum, or a native `Doctrine\DBAL\ArrayParameterType` enum. Use the appropriate array type for homogeneous integer/string lists. Immutable dates and enum labels use their mapped DBAL conversion names. Application input validation stays at the existing input boundary; this low-level helper does not validate every possible value/type combination.

For example, assume `WorkItem` has `primaryCheckpoint` and `secondaryCheckpoint` owning associations. Each `Checkpoint` maps a string `status` and a `commonorm_timestamp` field named `updated`. Generate those models from XML, then add this behavior to the concrete `WorkItemQuery`:

```php
namespace App\Database\query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use rizwanjiwan\commonorm\Types\TimestampType;

/** Application searches across the work item's two mapped checkpoints. */
class WorkItemQuery extends base\WorkItemQueryBase
{
    /** Stable name used to replace or clear this complete domain search. */
    private const string CHECKPOINT_AGE_GROUP = 'checkpoint_age';

    /** Match either checkpoint when its status and last-edit cutoff both match.
     * @param list<string> $statuses Status labels validated by the application's input boundary.
     * @param DateTimeImmutable $cutoff Exclusive edit cutoff using the mapped timestamp precision.
     * @return static This query with its named checkpoint search replaced.
     * @throws \LogicException If another named group is already open.
     * @throws \InvalidArgumentException If a custom predicate is empty.
     */
    public function filterByCheckpointAge(array $statuses, DateTimeImmutable $cutoff): static
    {
        $this->joinPrimaryCheckpoint()->joinSecondaryCheckpoint();
        $this->beginOrGroup(self::CHECKPOINT_AGE_GROUP);
        foreach (['related_primaryCheckpoint', 'related_secondaryCheckpoint'] as $alias) {
            $statusParameter = $this->bindValue($statuses, ArrayParameterType::STRING);
            $dateParameter = $this->bindValue($cutoff, TimestampType::NAME);
            $this->appendCondition($this->query->expr()->andX(
                $this->query->expr()->in($alias.'.status', $statusParameter),
                $this->query->expr()->lt($alias.'.updated', $dateParameter)
            ));
        }
        $this->endOrGroup();
        return $this;
    }

    /** Clear the checkpoint search while retaining ordinary filters and their bindings.
     * @return static This query with only the named checkpoint group cleared.
     * @throws \LogicException If another group is open.
     */
    public function clearCheckpointAge(): static
    {
        $this->beginOrGroup(self::CHECKPOINT_AGE_GROUP);
        $this->endOrGroup();
        return $this;
    }
}
```

The relationship aliases in this method are the aliases generated for those exact associations. The method owns these DQL details; callers continue to use named model methods. This example also assumes a mapped integer `tenantId` field on `WorkItem`:

```php
use App\Database\query\WorkItemQuery;

$query = WorkItemQuery::create($manager)
    ->filterByCheckpointAge(['Waiting'], new \DateTimeImmutable('2026-01-02 12:00:00'))
    ->filterByTenantId($authorizedTenantId);

$items = $query->orderById()->find();
```

The condition is `tenant matches AND ((primary status matches AND primary updated is older) OR (secondary status matches AND secondary updated is older))`. A status match on one checkpoint cannot combine with an old timestamp on the other. The generated tenant filter works before or after the compound method.

The following ownership rules apply:

1. Generated and custom bindings share one placeholder counter, so their names do not collide. Bind every caller value; keep DQL expressions and identifiers developer-owned.
2. Bind values inside the named group whose predicates use them. Repeating `filterByCheckpointAge()` replaces that group's conditions and removes its previous parameters. `clearCheckpointAge()` removes those predicates and parameters while retaining ordinary AND filters. Joins remain in place.
3. Bind parameters used by persistent JOIN clauses outside replaceable WHERE groups. Clearing a WHERE group does not remove a join that still needs its own parameters. An unused placeholder is not removed merely because its name does not occur in a supplied DQL string.
4. A supplied expression is captured as DQL text when appended. Build it completely first. Later mutation of its `Andx`/`Orx` children does not change the query. Clones have independent parameter objects and named groups; use immutable binding objects when values must remain independent.
5. Empty or whitespace-only predicates, including empty composites, throw `InvalidArgumentException`. Clear a named group by opening and closing it without appending a condition.
6. Empty status lists in this `IN` example match no rows. `bindValue()` owns binding, not the generated comparison API's empty-list rules; choose semantics deliberately for other custom predicates such as `NOT IN`.

Doctrine's expression builder can nest `andX()` and `orX()` trees inside one completed predicate. The `beginOrGroup()`/`endOrGroup()` methods still cannot nest named groups. Direct builder `where()`/`andWhere()`/`orWhere()` edits remain outside commonorm's condition ownership and can be overwritten by subsequent generated filters. Use `appendCondition()` to keep those predicates in normal composition. Neither helper accepts native database SQL in place of DQL.

## Native SQL in concrete repositories

Use the repository's existing manager connection when an operation needs actual database SQL. Keep the operation behind a named method with an explicit return type. This small aggregate illustrates the connection, generated identifier constants, and binding boundary:

```php
namespace App\Database\repositories;

use App\Database\entities\User;
use App\Database\repositories\base\UserRepositoryBase;

/** Application database operations for users. */
class UserRepository extends UserRepositoryBase
{
    /** Count stored users matching an email LIKE pattern through native SQL.
     * @param string $pattern Complete LIKE pattern; percent and underscore remain wildcards.
     * @return int Number of matching stored users.
     * @throws \Doctrine\DBAL\Exception If SQL execution fails.
     */
    public function countByEmailPattern(string $pattern): int
    {
        $connection = $this->entityManager->getConnection();
        $sql = 'SELECT COUNT(*) FROM '.$connection->quoteIdentifier(User::TABLE_NAME)
            .' WHERE '.$connection->quoteIdentifier(User::COL_EMAIL).' LIKE :email';

        return (int) $connection->executeQuery($sql, ['email' => $pattern])->fetchOne();
    }
}
```

```php
$total = User::getRepository($manager)->countByEmailPattern('%@example.test');
```

Generated constants and identifier quoting keep physical names tied to the model. Parameter placeholders bind values, not identifiers or SQL syntax. Arrays here are DBAL's parameter payload; normal model access still uses generated getters, setters, and filters.

Native parameters do not infer ORM mapping conversions. When binding enum labels or immutable dates, supply the mapped DBAL type explicitly in `executeQuery()`/`executeStatement()`'s third argument. Generated enum `..._TYPE` constants identify their registered conversion type; the project's manager initializes those registrations. Do not assume an untyped label is already its physical stored ordinal.

For an ordinary filtered count, `filterByEmail($pattern, Comparison::LIKE)->count()` already provides the generated API. A specialized repository method can hold SQL for reporting or database-specific features that need a separate operation.

Native SQL uses the same connection and participates in an active transaction, subject to the database's normal behavior. It does not automatically apply a query object's filters, ORM filters, authorization rules, or pending unflushed model changes. DBAL returns scalar or row data; convert fixed-shape application results into typed records. Entity hydration requires a deliberately configured Doctrine native query and result-set mapping.

For native writes, use DBAL's `executeStatement()` with bound values. Such writes bypass ORM change tracking and lifecycle callbacks. Refresh or clear affected managed state deliberately before relying on it. Never retry failed writes automatically. SQL that uses platform-specific features needs tests on that platform; MySQL SQL does not become SQLite SQL automatically.

## Current limits and common mistakes

1. Add methods to concrete query/repository classes. Do not edit generated bases to keep application behavior; the next build replaces them.
2. Named groups cannot nest. Completed Doctrine `andX()`/`orX()` trees can nest through protected `appendCondition()` with `bindValue()`. Do not assume Propel's `_or()`, `condition()`, or `combine()` methods exist.
3. There is no public `whereSql()`, `getQueryBuilder()`, or native SQL fragment method on commonorm queries. The protected Doctrine builder remains available to subclasses for deliberate customization, but it is not a stable predicate-composition boundary.
4. Do not mix direct `$this->query->where()`, `andWhere()`, or `orWhere()` calls with generated filters. Commonorm rebuilds WHERE from its owned conditions; a later generated filter or completed group can discard direct WHERE changes and leave their parameters behind. Use `addFilter()` for a single DQL comparison or `bindValue()`/`appendCondition()` for compound predicates. A separately owned repository query remains available when the operation needs its own query shape.
5. Physical `COL_...` constants are for database identifiers; DQL uses mapped property expressions. Public enum constants are values. Keep those roles separate.
6. A fetch join improves related-object loading but does not authorize access or supply an owner filter. A reference object does not prove an identifier exists.
7. Pagination, count, and first-result helpers work on clones. Query assignment does not clone, and a clone still shares its manager. Reset or replace request/job scope at the application boundary.
8. Related child scopes require an explicit `asExists()`/`asNotExists()` choice and one `end()`. Execute the retained parent. Custom methods reused in a child must use its assigned aliases.

See the [AI integration guide](AI-INTEGRATION.md) for repository-wide usage rules and the [migration guide](MIGRATING-FROM-PROPEL.md#5-port-handwritten-behavior) when porting existing callers.
