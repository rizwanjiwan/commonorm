# Standard Doctrine XML and generated PHP

The editable source is a standard Doctrine XML file for each concrete entity. Files are named with the fully qualified class, replacing namespace separators with dots, followed by `.dcm.xml`. Example: `App.Database.entities.User.dcm.xml`.

Commonorm validates against Doctrine's installed XSD. Its generator reads the definitions before PHP model classes exist; runtime metadata loading remains Doctrine's `XmlDriver`. Package-specific enum and accessor settings use Doctrine's existing `<options>` mechanism. There are no custom XML tags.

## Scalar columns

```xml
<field name="name" column="name" type="string" length="120" nullable="false"/>
<field name="created" column="created" type="commonorm_timestamp" nullable="false"/>
<field name="birthday" column="birthday" type="date_immutable" nullable="true"/>
<field name="attempts" column="attempts" type="integer" nullable="false">
  <options>
    <option name="unsigned">true</option>
    <option name="default">0</option>
  </options>
</field>
```

`name` determines the PHP property and named methods: `getAttempts()`, `setAttempts()`, `filterByAttempts()`, and `orderByAttempts()`. Column constants use the physical name: `COL_ATTEMPTS`. The table name is exposed as `TABLE_NAME`.

Supported public scalar representations:

| DBAL type | PHP value |
| --- | --- |
| `integer`, `smallint`, `commonorm_tinyint` | `int` |
| `bigint` | `int|string`, preserving values beyond PHP's integer range |
| `float`, `smallfloat` | `float` |
| `boolean` | `bool` |
| `string`, `text`, `ascii_string`, `guid`, `decimal` | `string` |
| Immutable date/time types and `commonorm_timestamp` | `DateTimeImmutable` |
| `json`, `simple_array` | `array` |

Properties also allow null while a newly constructed required field is uninitialized. Database nullability stays exactly as mapped. Required-field validation belongs at the application's normal validation boundary; the database enforces its constraints when persisting.

Defaults for ordinary numeric/string/boolean fields initialize new model properties. Ordinal defaults initialize their public label. Dynamic date defaults remain database definitions; application code should assign timestamps deliberately when required. No timestamp hooks are invented from column names.

## Ordinal enums

Propel enums use ordinal integer storage. Keep the original label order:

```xml
<field name="status" column="status" type="app_user_status" nullable="false">
  <options>
    <option name="commonormEnumValues">
      <option name="0">Active</option>
      <option name="1">Suspended</option>
    </option>
    <option name="default">0</option>
  </options>
</field>
```

Choose a unique type name for every independent definition. Imported definitions receive a class/column-derived identifier. A conflicting registration is rejected even if another project already registered that name in the same PHP process.

The build produces:

```php
User::STATUS_ACTIVE;       // Public label 'Active'; stored ordinal 0.
User::STATUS_SUSPENDED;    // Public label 'Suspended'; stored ordinal 1.
User::STATUS_VALUES;       // Original ordered labels.
User::STATUS_TYPE;         // Registered DBAL conversion name.

$user->setStatus(User::STATUS_ACTIVE);
$query->filterByStatus(User::STATUS_SUSPENDED);
```

Enum setters reject unknown labels. Hydration rejects unknown stored ordinals. MySQL uses the original `TINYINT` representation. Physical schema comparison uses an integer type for ordinal defaults, while runtime conversion exposes labels. This avoids a permanent diff caused by comparing quoted string defaults with integer defaults.

Do not reorder or remove existing labels without a reviewed data migration. Appending values preserves old ordinals. Native Doctrine `enum-type` mappings are currently rejected by the generator rather than generating a string property that Doctrine would hydrate with a PHP enum object.

## Owning relationships

Use concrete entity targets and a single join column:

```xml
<many-to-one field="user" target-entity="App\Database\entities\User">
  <join-column name="user_id" referenced-column-name="id" nullable="false"/>
</many-to-one>
```

This produces `getUser()`, `setUser(?User)`, `getUserId()`, `setUserId(...)`, `filterByUserId(...)`, `filterByUser(?User)`, `orderByUserId(...)`, and `joinUser(bool $fetch = false)`.

`setUserId()` resolves a managed reference through the bound scope. A reference proves neither ownership nor existence. Application authorization must happen before associating identifiers. Passing the actual authorized entity to `setUser()` is often clearer, especially with explicitly scoped managers.

Foreign key columns are mapped as associations rather than duplicated writable scalar properties.

Persistence cascades are explicit Doctrine mapping settings. The importer does not infer them from a foreign key. Persist a new related model first, or deliberately add `<cascade><cascade-persist/></cascade>` to the owning association when that graph-save behavior belongs to the application. Database deletion actions and ORM persistence cascades are different settings.

An exceptional scalar accessor name can be retained through standard entity options:

```xml
<options>
  <option name="commonormScalarNames">
    <option name="user">ownerUserId</option>
  </option>
</options>
```

Use `joinUser(true)` to hydrate related users in the same query. Generated relationship joins are LEFT JOINs; they do not supply owner filters or authorization. Domain queries may compose generated joins and filters. Keep generated field expressions in bases and deliberate custom DQL comparisons in concrete query methods using `addFilter()`. Compound predicates use `bindValue()` and `appendCondition()` with Doctrine expressions. Separately composed DQL belongs in concrete repositories when the operation needs its own query shape. See [relationship queries](QUERIES.md#relationships-and-joins), [custom expressions](QUERIES.md#custom-dql-expressions), and [compound conditions](QUERIES.md#compound-dql-conditions).

## Identifiers

Ordinary generated identifier:

```xml
<id name="id" column="id" type="integer">
  <generator strategy="IDENTITY"/>
</id>
```

Assigned string identifier:

```xml
<id name="email" column="email" type="string" length="254"/>
```

Derived identifier that is also a foreign key:

```xml
<id name="user" association-key="true"/>
<one-to-one field="user" target-entity="App\Database\entities\User">
  <join-column name="user_id" referenced-column-name="id" nullable="false"/>
</one-to-one>
```

The importer correctly uses one-to-one when a foreign key is the sole primary key. Derived identifiers may themselves be referenced by another owning relationship. Generated scalar setters resolve association-identified targets through `Scope::reference()`, which uses Doctrine `find()` to preserve typed entity properties. Review [reference queries, missing-row behavior, and deeper-identifier limits](REFERENCES.md) before using raw Doctrine `getReference()` in handwritten callers.

### Generated composite identifiers

For a composite identifier with one generated integer component, omit ORM's `<generator>` and declare that physical behavior using a standard option:

```xml
<id name="id" column="id" type="integer">
  <options><option name="commonormGenerated">true</option></options>
</id>
<id name="fileId" column="file_id" type="integer"/>
```

Doctrine ORM cannot generate one component of a composite identifier. The generated repository performs the initial MySQL or SQLite insert through bound DBAL parameters on its manager's existing connection, reads the native ID, and assigns it to the model. MySQL keeps its original physical composite primary key and native `AUTO_INCREMENT` column. Generation rejects multiple generated components, generated non-identifier fields in composite models, and non-integer generated components before writing PHP.

For example, after generating an `AuditRecord` with those identifiers and a `details` field:

```php
use App\Database\entities\AuditRecord;

$repository = AuditRecord::getRepository($manager);
$audit = (new AuditRecord())->setFileId($fileId)->setDetails('Deletion recorded');
// Set any other required mapped fields, such as a created timestamp, before saving.
$repository->save($audit);
$id = $audit->getId(); // Native database-generated value, populated on this object.

$loaded = $repository->query()->filterById($id)->filterByFileId($fileId)->requireOne();
$repository->remove($loaded);
```

Reads, updates, and removal still use the complete ORM identifier. The initial DBAL insert does not attach the original model to ORM or dispatch ORM insert lifecycle hooks. Reload it through the repository before managed updates/removal. A new model with an explicitly supplied ID follows ordinary ORM persistence. The generated insert does not flush unrelated pending ORM changes, open another connection, commit the caller's transaction, or retry failures. Its writes roll back with that transaction. Rollback cannot erase the ID already assigned to a PHP object; discard that object afterward. Composite counts fetch only identifier columns because Doctrine's standard count walker does not support them.

Deferred `persist()` explicitly rejects a missing generated component with
`LogicException`, before registration, INSERT, or flush. Use `save()` for native
generation. A new object with all identifier components explicitly supplied, or
a reloaded managed object, can use `persist()` followed by the caller's explicit
`flush()`. Do not pass the original native-inserted object back to `persist()` as
if it were a new model. See [deferred persistence and bounded
imports](QUERIES.md#deferred-persistence-and-bounded-imports).

#### SQLite physical layout

Schema creation, update/validation, and migration generation share this adaptation:

```sql
CREATE TABLE audit_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    file_id INTEGER NOT NULL,
    details VARCHAR(120) NOT NULL
);
CREATE UNIQUE INDEX audit_records__commonorm_identifier
    ON audit_records (id, file_id);
```

Doctrine still identifies each model by both `id` and `fileId`. SQLite's physical primary key is the generated integer, which is globally unique. The unique index retains the original identifier columns in their original order; an existing full-identifier unique index is reused. A conflicting index name fails explicitly. Other identifier columns remain non-null, and existing indexes and foreign keys remain in place.

`INTEGER PRIMARY KEY` already generates IDs. `AUTOINCREMENT` changes the automatic allocation policy so a previously committed ID is not reused after its row is deleted. It does not promise gap-free IDs, and rolled-back allocations may be reused. Explicitly assigning an old ID can also reuse it after deletion. See [SQLite's identity documentation](https://www.sqlite.org/autoinc.html).

The complete unique index supports a native foreign key to the full pair:

```sql
CREATE TABLE audit_references (
    audit_id INTEGER NOT NULL,
    audit_file_id INTEGER NOT NULL,
    FOREIGN KEY (audit_id, audit_file_id)
        REFERENCES audit_records (id, file_id)
);
```

An existing `id` combined with a different `file_id` is rejected. A unique constraint/index on the complete parent pair is required for this reference; uniqueness of `id` alone does not supply that SQLite parent-key declaration. See [SQLite's foreign-key index requirements](https://www.sqlite.org/foreignkeys.html#required_and_suggested_database_indexes). This demonstrates the database constraint; generation of composite ORM associations remains unsupported.

#### Existing SQLite tables

Insertion compatibility and schema freshness are separate checks. A legacy table whose `id` is already an `INTEGER PRIMARY KEY` can generate IDs through the repository even if it lacks the new full-identifier unique index. Saving does not alter that table or create the missing index. `migrations:diff` exposes the addition for review; apply the reviewed migration and require empty follow-up diffs. Do not suppress it in schema comparison.

A retained legacy table without the `AUTOINCREMENT` keyword keeps its existing automatic ID reuse policy. DBAL's SQLite introspection represents both forms as an auto-increment integer primary key; an empty schema diff alone does not prove the keyword is present. Inspect the actual `CREATE TABLE` SQL and test deletion/non-reuse if that guarantee is required. Commonorm-created tables include the keyword.

Former commonorm SQLite tables used a physical composite key with no native generated component. Rebuild the PHP bases and review the generated SQLite migration that changes the physical key and adds the full-identifier unique index. Existing IDs are copied unchanged. If an `id` appears on multiple rows with different `file_id` values, the new SQLite primary key cannot represent those rows. Resolve that data deliberately before applying the migration. The package does not renumber or discard duplicate IDs. Keep foreign-key enforcement enabled and verify existing dependent rows as part of any reviewed table rebuild.

After upgrading the package, use the application's SQLite configuration and its normal review workflow:

```sh
vendor/bin/commonorm build
vendor/bin/commonorm build --check
vendor/bin/commonorm orm:schema-tool:update --dump-sql
vendor/bin/commonorm migrations:diff
# Review the generated SQL and resolve conflicting existing identifiers before execution.
vendor/bin/commonorm migrations:migrate --dry-run
vendor/bin/commonorm migrations:migrate
vendor/bin/commonorm orm:validate-schema
vendor/bin/commonorm migrations:diff --allow-empty-diff
```

These SQLite SQL migrations are specific to SQLite; generate and review MySQL SQL separately. Recreate disposable fixture databases through the current tools when their old contents do not need to be retained.

## Indexes and MySQL table options

```xml
<indexes>
  <index name="created" columns="created"/>
  <index name="search_text" columns="body" flags="fulltext"/>
</indexes>
<unique-constraints>
  <unique-constraint name="user_email_unique" columns="email"/>
</unique-constraints>
<options>
  <option name="engine">InnoDB</option>
  <option name="charset">utf8mb4</option>
  <option name="collation">utf8mb4_unicode_ci</option>
</options>
```

Use one entity `<options>` container when combining these with accessor options. MySQL index names are retained. SQLite adds a table prefix because index names are database-wide and reports the FULLTEXT substitution.

Propel `LONGVARCHAR` imports as `text` with length 65535, preserving MySQL `TEXT`. `CLOB` imports with length 4294967295, preserving MySQL `LONGTEXT`. Logical Propel `TIMESTAMP` describes a date/time value; it does not prove whether older migrations created physical MySQL `DATETIME` or `TIMESTAMP`. Explicit `sqlType="DATETIME"` selects `datetime_immutable`; explicit `sqlType="TIMESTAMP"` selects `commonorm_timestamp`. Both overrides are supported for logical `DATETIME` and `TIMESTAMP`, with case and surrounding whitespace normalized. Unsupported precision/modifiers fail explicitly. Without a physical override, logical `TIMESTAMP` retains a provisional `commonorm_timestamp` translation and emits a column-specific report/logger notice. Check existing DDL before using it as a production mapping. The SQLite timestamp converter retains microseconds. Date formatting and timezone normalization remain application concerns.

Temporal defaults are imported only when explicitly supplied through `default` or `defaultValue`. Requiredness never implies `CURRENT_TIMESTAMP`, even with MySQL driver/vendor context or an explicit physical `TIMESTAMP`. Missing temporal defaults produce a report/logger notice because old migrations may have supplied behavior absent from XML. Explicit `CURRENT_TIMESTAMP` remains a schema default; ORM inserts can supply null instead of omitting a column, so generated entities still need deliberate timestamp assignment.

MySQL context is established by the configured `pdo_mysql` driver or MySQL vendor settings on the database or table. Vendor settings preserve MySQL source semantics even when importing for SQLite tests. Without those hints, the importer does not infer MySQL-only names. Temporal defaults are never inferred in either context. When a MySQL source schema has no vendor hints, import with its MySQL connection configuration before adapting the mappings for another database.

For example, this source definition explicitly preserves required physical DATETIME without a default:

```xml
<column name="created" type="TIMESTAMP" sqlType="DATETIME" required="true"/>
```

Its Doctrine field uses `type="datetime_immutable" nullable="false"` with no default option. A nullable physical DATETIME uses `nullable="true"`; MySQL may render its absent default as `DEFAULT NULL`. A genuine physical TIMESTAMP uses `commonorm_timestamp`. Do not replace all timestamps with datetimes: existing databases can contain both.

XML cannot recover omitted production defaults, index prefix lengths, or column collations. Reconcile those details from existing database DDL in application-owned mappings. This importer does not inspect a live database. Fresh DDL from a currently installed Propel version proves generator agreement, not compatibility with tables created by older migrations. Preserve reviewed historical SQL as a separate regression reference. Require an empty schema comparison before recording a baseline; do not apply proposed DDL merely to make validation pass.

The importer also retains Propel's implicit foreign-key constraint and supporting index names. A single-column foreign key needs no extra index when the column is first in an existing primary, unique, or ordinary index. Otherwise the importer adds an explicit ordinary index with Propel's derived name, including its explicit-name substitution rule. A conflicting ordinary/unique index name stops import before any mappings are written. These declarations prevent unnecessary index rename migrations when adopting an existing MySQL database.

## Propel import compatibility

### Database vendor defaults

MySQL `Engine`, `Charset`, and `Collate` settings may be declared on the Propel `<database>` or on individual tables. Database values become defaults for each table. A table overrides only the keys it supplies:

```xml
<database name="default">
  <vendor type="mysql">
    <parameter name="Engine" value="InnoDB"/>
    <parameter name="Charset" value="utf8mb4"/>
    <parameter name="Collate" value="utf8mb4_unicode_ci"/>
  </vendor>
  <table name="documents" phpName="Document">
    <column name="id" type="INTEGER" primaryKey="true" autoIncrement="true" required="true"/>
    <vendor type="mysql">
      <parameter name="Collate" value="utf8mb4_bin"/>
    </vendor>
  </table>
</database>
```

This table retains `InnoDB` and `utf8mb4` and uses `utf8mb4_bin`. Import writes the resolved values as standard Doctrine entity options. Database-level vendor settings also establish MySQL source context for supporting foreign-key indexes. Temporal defaults still require explicit declarations.

### FULLTEXT scope

A MySQL `Index_type=FULLTEXT` parameter inside an individual Propel `<index>` becomes a standard Doctrine index with `flags="fulltext"`. Multiple indexed columns retain their original order. Ordinary, unique, and foreign-key-supporting indexes keep their own definitions.

The same parameter at **table level** is accepted as a known inert hint. Propel chooses index types from each index's own vendor information; it does not inherit a table-level FULLTEXT value for every index. Commonorm records that handling in `propel-import-report.md` and the configured logger. A table with only the table-level hint still has ordinary indexes. Unsupported values and FULLTEXT declarations on unique constraints remain explicit import errors.

MySQL creates actual FULLTEXT indexes. SQLite substitutes an ordinary index and reports that substitution; it does not gain MySQL full-text search behavior. Put native `MATCH ... AGAINST` searches behind a named concrete repository method using its existing connection, as described in the [query guide](QUERIES.md#native-sql-in-concrete-repositories).

### Logical and physical numeric types

Propel logical type names are normalized before interpreting lengths, defaults, enum ordinals, or physical storage. `integer`, `Integer`, and `INTEGER` therefore produce the same typed API. This also applies to supported lowercase `enum`, `boolean`, `decimal`, `timestamp`, and text types.

Enum labels keep their exact spelling and original zero-based order. For example, `type="enum" valueSet="Draft, Submitted, Archived" default="Submitted"` exposes those three strings and stores the default as ordinal `1`. A required column stays `NOT NULL`; an optional column without a default starts as `null`. Both `default` and `defaultValue` select labels from the original value set. Normalizing the type name does not normalize labels or make an unknown default valid.

Supported explicit numeric declarations are translated through existing DBAL types and options:

| Propel declaration | Doctrine mapping | MySQL storage |
| --- | --- | --- |
| `type="INTEGER" sqlType="int(11)"` | `integer` | Signed INT |
| `type="integer" sqlType="int(11) unsigned"` | `integer` with `unsigned=true` | Unsigned INT |
| `type="BIGINT" sqlType="bigint(20) unsigned"` | `bigint` with `unsigned=true` | Unsigned BIGINT |
| `type="BIGINT" sqlType="int unsigned"` | `integer` with `unsigned=true` | Unsigned INT |
| `type="BIGINT" sqlType="int(11)"` | `integer` | Signed INT |
| `type="INTEGER" sqlType="bigint(20) unsigned"` | `bigint` with `unsigned=true` | Unsigned BIGINT |
| `type="FLOAT" sqlType="float"` | `smallfloat` | FLOAT |
| `type="float" sqlType="float unsigned"` | `smallfloat` with `unsigned=true` | Unsigned FLOAT |

The corresponding declarations without integer display widths remain supported. SQL keyword case and ordinary whitespace are normalized. Integer display widths do not change integer storage size. FLOAT uses DBAL `smallfloat` to preserve single precision on MySQL; DBAL `float` emits DOUBLE PRECISION there. Plain Propel FLOAT also maps to `smallfloat`. DOUBLE/REAL keep the double-precision mapping unless a supported explicit FLOAT override is supplied.

For logical `INTEGER` and `BIGINT`, an explicit supported `INT` or `BIGINT` declaration selects storage even when the logical width differs. It also selects the existing generated scalar contract: physical INT uses PHP `int`; physical BIGINT uses `int|string`. Getters and setters also accept/return `null` for uninitialized fields, and filters accept the corresponding scalar or list. Association ID methods derive their type from the referenced identifier. A logical BIGINT stored as INT therefore does not cause a migration that widens the column to BIGINT.

Public PHP floating-point values remain `float`. SQLite uses its native numeric storage and does not reproduce MySQL's single-precision rounding or unsigned-range checks. Verify those guarantees on MySQL. Arbitrary SQL declarations, overrides across unrelated logical type families (such as VARCHAR or ENUM to INT), unsupported modifiers such as `ZEROFILL`, and misspelled attributes remain errors before any mapping files are written. Raw source SQL is not copied into a platform-specific column definition.

### Explicit junction entities

`isCrossRef="true"` marks a Propel join table for relationship scaffolding. Commonorm imports it as an explicit entity, preserving primary-key order, owning foreign keys, indexes, and additional columns. It reports that choice in the import report and logger. The flag accepts XML boolean spellings `true`, `false`, `1`, and `0`.

For example, a `document_labels` table with identifier columns `document_id` and `label_id` becomes a concrete `DocumentLabel` entity with two association identifiers. Callers use generated methods such as `setDocument($document)`, `setLabel($label)`, `filterByDocumentId($id)`, and `filterByLabelId($id)`. A mapped `weight` column remains a normal typed field. The complete pair remains unique, and database foreign keys stay active. Importing this metadata does not create implicit many-to-many collections or inverse compatibility methods.

Existing application-owned XML is never overwritten. To compare an older import with these translations, import into a temporary project, review the mapping differences, then rebuild the application's generated bases from its reviewed XML. Keep physical schema comparison and migration review in the normal workflow.

## Deliberate generation limits

The current generator requires one concrete entity per conventional file. It supports owning one-to-one/many-to-one associations to single primary-key columns, including derived keys. It does not generate inverse/to-many collections, embeddables, entity inheritance, composite foreign keys, sequences/custom ID strategies, native PHP enums, or arbitrary third-party DBAL field types. Unsupported generation features fail clearly. Doctrine itself has broader capabilities; adding a generator capability requires a corresponding PHP contract and tests.

The importer covers every feature present in the retained 60-table reference fixture. Additional Propel behaviors, vendor settings, custom SQL overrides, and unknown attributes are rejected rather than guessed. Propel `phpName` values are retained; the configured namespace replaces the old Propel namespace. Inverse `refPhpName` collection APIs are intentionally handled during application migration, not generated as compatibility collections.
