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

The importer correctly uses one-to-one when a foreign key is the sole primary key. Derived identifiers may themselves be referenced by another owning relationship.

For a composite identifier with one MySQL-generated component, omit ORM's generator and declare that physical behavior using a standard option:

```xml
<id name="id" column="id" type="integer">
  <options><option name="commonormGenerated">true</option></options>
</id>
<id name="fileId" column="file_id" type="integer"/>
```

Doctrine ORM cannot generate one component of a composite identifier. The generated repository performs the initial MySQL insert through bound DBAL parameters and sets the returned identifier. Normal managed updates, reads, and deletes use ORM. That inserted object is not automatically attached to ORM's identity map; reload it through the repository before subsequent managed updates. SQLite fixtures must supply the generated component explicitly. Composite counts fetch only the identifier columns because Doctrine's standard count walker does not support composite identifiers.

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

Propel `LONGVARCHAR` imports as `text` with length 65535, preserving MySQL `TEXT`. `CLOB` imports with length 4294967295, preserving MySQL `LONGTEXT`. `TIMESTAMP` imports as `commonorm_timestamp`, preserving the physical MySQL type. The SQLite timestamp converter retains microseconds. Date formatting and timezone normalization remain application concerns.

For MySQL source context, a required `TIMESTAMP` with no explicit default imports with `<option name="default">CURRENT_TIMESTAMP</option>`, matching Propel's MySQL DDL. Explicit `default`/`defaultValue` takes precedence; nullable timestamps gain no inferred default. These are schema defaults. Generated entity insertion still requires deliberate timestamp assignment because ORM inserts can supply null instead of omitting the column.

MySQL context is established by the configured `pdo_mysql` driver or a table's MySQL vendor settings. Vendor hints preserve that table's MySQL semantics even when importing for SQLite tests. Without either hint, the importer does not infer MySQL-only defaults or names. When a MySQL source schema has no vendor hints, import with its MySQL connection configuration before adapting the mappings for another database.

The importer also retains Propel's implicit foreign-key constraint and supporting index names. A single-column foreign key needs no extra index when the column is first in an existing primary, unique, or ordinary index. Otherwise the importer adds an explicit ordinary index with Propel's derived name, including its explicit-name substitution rule. A conflicting ordinary/unique index name stops import before any mappings are written. These declarations prevent unnecessary index rename migrations when adopting an existing MySQL database.

## Deliberate generation limits

The current generator requires one concrete entity per conventional file. It supports owning one-to-one/many-to-one associations to single primary-key columns, including derived keys. It does not generate inverse/to-many collections, embeddables, entity inheritance, composite foreign keys, sequences/custom ID strategies, native PHP enums, or arbitrary third-party DBAL field types. Unsupported generation features fail clearly. Doctrine itself has broader capabilities; adding a generator capability requires a corresponding PHP contract and tests.

The importer covers every feature present in the retained 60-table reference fixture. Additional Propel behaviors, vendor settings, custom SQL overrides, and unknown attributes are rejected rather than guessed. Propel `phpName` values are retained; the configured namespace replaces the old Propel namespace. Inverse `refPhpName` collection APIs are intentionally handled during application migration, not generated as compatibility collections.
