# Architecture

Commonorm owns code generation and a typed query/persistence API. Doctrine owns ORM metadata, SQL/query execution, the identity map, repository caching, migration ordering/history, and fixture execution. Symfony Console owns CLI parsing and presentation. Commonpub owns shared application configuration, logging, and temporary-directory settings.

```mermaid
flowchart TD
    Propel[Existing Propel schema] --> Import[Propel importer]
    Import --> XML[Editable standard Doctrine XML]
    XML --> Build[Commonorm build]
    Build --> Bases[Generated entity/query/repository bases]
    Build --> Glue[Generated enums, types, factory bootstrap]
    Build --> Manifest[Portable mapping summary JSON]
    Manifest --> ORM
    Bases --> Concrete[Application concrete classes]
    XML --> Driver[Doctrine XML driver]
    Driver --> ORM[Doctrine ORM]
    ORM --> Schema[Shared physical schema provider]
    Schema --> MySQL[MySQL definitions]
    Schema --> SQLite[Explicit SQLite adaptations]
    Schema --> Migrations[Native Doctrine Migrations]
    CLI[Symfony Console application] --> Build
    CLI --> Migrations
    CLI --> Fixtures[Doctrine Data Fixtures]
    CLI --> ORM
```

## Package structure

| Directory | Responsibility |
| --- | --- |
| `src/Mapping` | Standard XML validation and typed generation definitions before classes exist |
| `src/Generation` | Explicit PHP emission, ownership checks, atomic writes, and freshness checking |
| `src/Import` | Known Propel schema translation and application migration report |
| `src/Query` | Incremental bound expressions, grouping, cloning, execution, and typed pages |
| `src/Runtime` | Project bootstrap, request/job scope, factory, and managed-table filtering |
| `src/Types` | Immutable timestamps and unchanged ordinal enum representations |
| `src/Platform` | Explicit MySQL/SQLite schema preparation contract |
| `src/Migration` | Shared physical schema, native diff integration, PHP data-migration execution |
| `src/Console` | Symfony commands and registration of native Doctrine commands |
| `resources` | Editable configuration/fixture/migration scaffolds |
| `tests` | Independent schema expectations and real generated-code/database/CLI execution |

## One editable mapping source

Each standard XML entity describes its complete fields/owning associations and registers its concrete repository. The generated base contains inherited protected properties. Doctrine maps those properties through the concrete entity's XML. This keeps the input directly usable by Doctrine without asking users to edit generated XML or maintain matching PHP attributes.

Code generation cannot require PHP classes to already exist: that would make the first build impossible. `MappingReader` validates XML with Doctrine's installed XSD and extracts typed `Model`, `Field`, and `Association` definitions for emission. Runtime mappings are still loaded by the upstream XML driver. Unsupported generation capabilities fail explicitly.

Shared runtime implementations are maintained in the package. Generated per-project classes expose explicit method signatures and native return types where possible, with PHPDoc generics for model lists/pages. Public enum values remain named entity constants; comparison and ordering are closed PHP enums.

## Safe regeneration

The complete mapping graph is rendered before files are replaced. Relationships, generated PHP syntax, and base ownership are checked before the first write. Each write uses a temporary file and rename. A build interrupted between files can be rerun; it is not a multi-file transactional filesystem operation.

Generated files are replaceable only when their marker identifies them as package-owned. Concrete classes are never replaced. `build --check` does not write. Renaming/removing a model requires deliberate cleanup of its old files/callers; no application-source deletion is inferred from a missing mapping.

## Query and manager behavior

Every named filter immediately adds a parameter-bound Doctrine expression. Domain searches can group named filters with replaceable OR groups. Each query owns its builder and parameter counter. Clones own separate builders, parameters, and group expressions. Pagination/count/find-one work on clones, preserving later exports.

The shared `addFilter()` boundary validates a complete operand before changing query state. Membership lists are checked in full before the binding pass, so a late invalid member cannot leave an orphaned parameter, advance the counter, or acquire named-group ownership. Pattern comparisons require strings before binding. Rejected filters preserve earlier predicates and bindings, including valid terms in an active group. Opening/replacing a group remains a separate explicit operation; rejecting a filter does not undo that operation or close the group. Generated field-type guards and typed signatures remain in their existing bases.

Ordinary filters and different named groups combine with AND; conditions inside one group combine with OR. Starting the same group name replaces its predicates and bindings. An empty completed group contributes no predicate. Named groups cannot nest, and execution/cloning requires all groups to be closed. Completed Doctrine expression trees can nest through `appendCondition()`, including `(A AND B) OR (C AND D)`.

Generated filters and custom single comparisons use `addFilter()`. For compound predicates, concrete query methods use protected `bindValue()` and `appendCondition()` with Doctrine's existing expression builder. Both paths share the unique parameter counter and named-group ownership. Binding accepts registered conversion names and native DBAL scalar/list enums. Predicates are rendered to DQL at append time, avoiding shared mutable expression trees and preserving clone independence without another expression hierarchy. Empty predicates are rejected through the existing invalid-argument boundary.

Direct Doctrine builder WHERE edits are not tracked there: a subsequent generated filter or completed group rebuilds WHERE and can discard those edits. Separately owned DQL and native SQL can live in concrete repositories using the existing manager/connection. Native SQL has explicit result mapping and managed-state considerations; there is no general raw SQL condition API on generated queries. See the [query guide](QUERIES.md) for supported patterns and limits.

Generated `query/child/<Model>ChildQuery` classes extend each concrete application query and add
only `asExists()`, `asNotExists()`, and `end()`. Parent `use...Query()` methods derive their
relationships from the child's owning XML association. No inverse collection mapping is needed.
The runtime's internal typed `RelatedQueryContext` fixes the parent, relationship, and identifier
expression while the child selects its mode. Generated filters use an assigned root alias;
separate child namespaces permit transferring typed parameters without rewriting DQL. `end()`
captures a correlated Doctrine subquery and gives all its bindings to the parent's current named
group or ordinary AND conditions. Parent edits wait for an open child; completed children cannot
be reused. Only completed parent queries execute or clone. The ordinary query API retains its
existing boolean `exists()` and does not expose child mode/completion methods.

Generated repositories extend the shared repository and return concrete queries. Doctrine supplies and caches the repository instances; there is no parallel repository cache. Common save/remove operations check the mapped model before flushing. A normal flush writes the manager's pending unit of work, including other managed changes.

`EntityInterface` declares static `getRepository()` with an optional manager. Generated entity bases use covariant concrete repository return types. Query `delete()` selects matched models, calls ORM removal, and flushes once, preserving lifecycle behavior and database restrictions. It returns the selected root count rather than a database cascade count.

Strict pagination remains the default. `PaginationMode::PROPEL` makes legacy page-zero, negative-page, and clamping behavior explicit at the caller. Completed pages provide link windows without more queries. `distinct()` handles duplicate root-only SQL selections. `withCollectionPagination()` opts into Doctrine ORM's `OffsetPaginator`/`Window` strategy for limited reads when custom joins multiply root rows. Unlimited reads remain direct ORM queries. Composite-root counts retain their scalar-key fallback; Doctrine's collection pagination requires a single-column root identifier.

`Project` reads commonpub lazily through `Configuration::fromCommonConfig()`. This is the boundary between commonpub's string settings and typed package settings. It respects previously initialized application state. Explicit `Configuration` construction and logger injection avoid global initialization for tests and embedding. There is no second runtime configuration parser or generated PHP configuration loader.

CLI list/help/init do not initialize an application logger or database. Init inspects existing key names only to append missing defaults; commonpub parses their runtime values. Build needs configuration and uses the application logger, but does not open the ORM database. An application's optional commonpub database logger can have its own connection behavior.

Runtime factory setup uses PHP 8.5 native lazy objects. `ENV=dev` or `test` selects Symfony's in-memory metadata cache. Other environments use its PHP-file cache under commonpub's temporary directory, with cache namespaces incorporating the project and mapping hashes. The generated concrete factory is honored by project bootstrap and data migrations. Explicit connections retain their existing owner.

Build also emits a deterministic `commonorm-mappings.json` beside generated classes. `Runtime\MappingManifest`
owns this generation/runtime serialization boundary and returns the existing typed `RuntimeMappingInformation`.
Production reads its validated enum/table summary and portable fingerprint without opening XML or XSD files.
Freshness is verified during `build --check`, migration configuration, and schema create/update/validate work.
Absent or incompatible artifacts use the existing content-hashed runtime cache; dev/test ignore artifacts.
Doctrine retains its standard XML driver and host-local metadata cache. Immutable releases must ship matching
XML, generated files, and dependencies together; live production XML edits are deliberately not detected.

Without a compatible generated manifest, production initialization hashes the mapping catalog and reuses a validated runtime summary through Symfony's filesystem cache. Only misses on this fallback path construct mapping models and perform CommonORM XML/XSD validation. Enum registration and owned-table filtering run from the typed summary on every initialization, including the manifest path. See [runtime cache](RUNTIME-CACHE.md) for invalidation and deployment requirements.

`Project` owns its default manager; `Scope` is the explicit static query binding. Default lookup rebinds the cached default every time. `Project::useManager()` changes both references and installs the project's existing migration listener once per manager. Low-level `Scope::useManager()` does not change the project's default, allowing migration-specific managers to remain separate. `beginJob()` creates through the configured factory on the retained connection before closing the old identity map. `recoverAfterFailure()` replaces only a closed default and never retries writes. `reset()` releases the cached default and only clears a static binding it owns. Connections and caller transaction resolution remain with their owner.

## Physical schema and platform extension

`Migration\SchemaProvider` starts with Doctrine's own `SchemaTool` representation. It preserves exceptional physical details that cannot be expressed as ORM-generated identifiers, then applies one registered platform implementation. Ordinal enum DDL uses physical integer declarations/defaults while runtime conversion returns public labels.

MySQL leaves its original physical definitions intact. SQLite qualifies index names and substitutes ordinary indexes for FULLTEXT with a notice. For composite ORM identifiers with one generated integer component, SQLite uses that component as its physical `INTEGER PRIMARY KEY AUTOINCREMENT` and retains a unique index on the original complete identifier. The integer primary key supplies native generation; `AUTOINCREMENT` prevents automatic reuse of committed IDs after deletion. Other identifier columns remain required. Mapping source files and complete ORM identifiers are preserved.

Generated repositories use the manager's existing DBAL connection to insert the non-generated values and retrieve the native ID on both MySQL and SQLite. They keep caller transactions intact and assign the returned value to the original model. Initial insertion remains outside ORM's unit of work and insert hooks; subsequent managed updates/removal require reloading by the complete identifier. No allocator table or application fixture workaround is needed. Rolled-back objects must be discarded because their PHP identifiers cannot be rolled back.

The shared repository's model-validated `persist()` delegates to Doctrine without
flushing; `save()` retains its immediate manager-wide flush. Generated composite
repositories reject deferred persistence when the native component is missing.
Complete explicitly supplied identifiers and reloaded managed models use
ordinary deferred ORM persistence. Callers own bounded reads, related-model
preloads, flush/clear boundaries, and transaction resolution; no callback batch
framework or write replay is introduced. See [the public persistence
contract](QUERIES.md#deferred-persistence-and-bounded-imports).

Legacy SQLite tables with native integer primary keys can support insertion before they contain the full-identifier unique index. The missing index is a real schema difference. Native migration generation exposes it for review, and follow-up diffs must be empty after application. Former package tables with physical composite keys require a reviewed key conversion. Duplicate IDs across different complete identifiers block that conversion; the package does not renumber them. SQLite's stronger global integer-ID uniqueness is an explicit platform limit. See [the schema guide](SCHEMA.md#generated-composite-identifiers).

The Propel importer preserves explicit temporal defaults and physical DATETIME/TIMESTAMP `sqlType` overrides through existing DBAL types and standard Doctrine options. Requiredness never implies a default. Logical TIMESTAMP without a physical override remains a reported provisional translation; existing DDL must establish historical storage. For MySQL source context, the importer also writes Propel-derived supporting foreign-key index names using original column order and leftmost index coverage, including primary and unique keys. This is a one-time import translation; runtime schema generation still uses the standard XML and provider. Schema details omitted from XML require consumer mapping reconciliation before baselining.

Database-level engine/charset/collation defaults resolve per table before XML emission, with table values overriding only supplied keys. That scope also establishes MySQL source context for SQLite test imports. Logical type names are normalized once per column so type selection, lengths, defaults, and ordinal enums use the same interpretation. Exact enum labels, ordinal order, defaults, and nullability remain intact. Supported integer declarations select the effective INT/BIGINT storage for logical INTEGER/BIGINT columns even when the logical width differs. That DBAL type also drives generated scalar and related identifier methods. Integer display widths do not change storage; physical FLOAT uses DBAL's existing `smallfloat`. Source SQL is validated against known translations instead of being copied into raw column definitions.

Index-level FULLTEXT declarations become standard index flags. A table-level FULLTEXT hint has no index-default effect in Propel; the importer accepts and explains it in its report and logger. `isCrossRef` remains an explicit entity with its ordered composite identifier and owning associations. These choices add no custom XML driver, implicit many-to-many generator, or runtime schema parser.

`PlatformInterface` declares `supports(AbstractPlatform)` and `prepareSchema(Schema)`. To add a future platform, implement that contract, cover its native SQL/introspection behavior, and pass it in an explicit `SchemaProvider` implementation list. The same provider can be supplied to `Console\Application::create($root, $project, $provider)`. No PostgreSQL implementation or extra platform switch has been added.

Doctrine already supplies the connection/platform SQL abstractions. A future implementation should use those facilities and keep additional type/declaration behavior beside its platform. It should not add a second query engine or scatter driver-name tests across generated models.

## Native CLI integration

`Console\Application` registers Doctrine ORM and Migrations command classes into a normal Symfony Console application. Create/update/validate commands extend their ORM counterparts because they must consume the same physical schema as migration diffs. Native options and command names remain familiar.

The migration diff generator extends Doctrine's implementation only to apply a temporary exclusion for the migration-history table while retaining the configured table-ownership and optional regex filters. The original filter is restored afterwards so metadata storage can still inspect its own table. A named lazy factory integrates this with Doctrine's dependency factory without anonymous callbacks or eager bootstrap.

## PHP data migrations

Doctrine calls migration hooks even during dry runs. Therefore an arbitrary ORM write inside an ordinary migration hook is unsafe as a preview implementation.

`DataMigration` declares a required typed `migrateUp()` method and final execution boundaries. A Doctrine version-executing listener provides a fresh manager on the runner's connection and the actual dry-run flag. During a preview, the PHP data operation is skipped. During real execution, it shares the runner's transaction and version history. Failure propagates without recording the version. Schema changes remain separate SQL versions because MySQL DDL commits implicitly.

## Independent verification

The retained Propel schema is a structural fixture, not a production dependency. Tests compare its independently parsed definitions with generated model/mapping behavior and real database introspection. They also exercise bound comparisons, enum ordinals, timestamps, repository type rejection, cloning, pagination, named search replacement, CLI bootstrap, fixtures, SQL migration round trips, PHP dry runs, and transactional failures.

An independently retained Propel 2.0.1 MySQL SQL fixture creates an empty owned database before commonorm import. Tests require an empty diff against those existing tables and record a baseline without table changes. The same runtime contracts execute against both schema builders. Fixture provenance is documented beside the SQL.

MySQL tests create/drop uniquely owned databases only. Package tests use independent schema fixtures and require no consuming application's runtime or database. Application-level behavior must still be validated by the consuming project's own migration tests.
