# Verification record

Verified on **2026-12-08**. This records reusable package behavior. Consuming applications require their own integration checks.

## Starting point

The commonorm directory initially contained no project files or tests. Package tests use an independent 60-table Propel reference fixture and small focused schemas. They create their own generated models and test databases without requiring an application checkout.

## Package checks

| Check | Result |
| --- | --- |
| Baseline before commonpub integration, PHP **8.5.13**, SQLite and isolated **mysql:8.4** service | **41 tests, 3,164 assertions; all passed** |
| Documented Docker/Compose environment after commonpub integration, PHP **8.5.13**, SQLite and isolated MySQL **8.4.13** service | **62 tests, 3,256 assertions; all passed** |
| Host PHP **8.6.0**, SQLite/non-MySQL suite after commonpub integration | **59 tests, 950 assertions; all passed** |
| Baseline before compound-condition support, host PHP **8.6.0**, non-MySQL suite | **59 tests, 950 assertions; all passed** |
| Compound-condition support, PHP **8.5.13**, SQLite and isolated MySQL **8.4.13** | **77 tests, 3,296 assertions; all passed** |
| Compound-condition support, host PHP **8.6.0**, non-MySQL suite | **73 tests, 984 assertions; all passed** |
| Baseline before schema/runtime compatibility fixes, host PHP **8.6.0**, non-MySQL suite | **73 tests, 984 assertions; all passed** |
| Schema/runtime compatibility fixes, PHP **8.5.13**, SQLite and isolated MySQL **8.4.13** | **106 tests, 5,760 assertions; all passed** |
| Schema/runtime compatibility fixes, host PHP **8.6.0**, non-MySQL suite | **94 tests, 1,098 assertions; all passed** |
| Additional isolated local MySQL image during development | **3 native MySQL tests, 2,306 assertions; passed** |
| Composer manifest and lock validation | `composer validate --strict` passed |
| Separate Composer consumer with runtime dependencies only, host PHP **8.6.0** | Installed commonorm through a path repository and commonpub from its VCS main revision; list/help worked before config; generated CLI proxy and model; created/validated schema; saved and queried a row; commonpub logging and freshness check passed |
| Second Composer consumer with symlinked commonpub checkout, host PHP **8.6.0** | Independently initialized config; generated model and schema; repository round trip, log output, and freshness check passed with the actual commonpub source location outside the consumer |

Locked core dependencies include Doctrine ORM **3.8.0**, DBAL **4.6.0**, Migrations **3.10.0**, Data Fixtures **2.3.0**, Symfony Console/Cache **8.2.0**, PHPUnit **12.5.48**, and commonpub **dev-main at `2f896f2c9e1e26be75952586a29e6b19d8f68e6a`**. Commonpub supplies Monolog **3.13.0**.

The complete retained source schema has **60 tables, 548 columns, 72 ordinal enum columns, 51 foreign keys, 123 explicit indexes, and 3 unique constraints**. Tests check imported definitions, actual metadata loading, actual SQLite schema creation, and MySQL physical introspection. Fresh schemas produce empty follow-up comparisons.

Behavior checks include all comparison operators, null/empty-list behavior, bound text, enum labels and stored ordinals, invalid stored values, date precision, pagination/export independence, cloned searches, named OR-group replacement, repository type rejection/caching, owning and derived-key associations, composite identifiers, custom factory use, regeneration ownership, timestamp collision protection, fixtures, SQL migration reversal, PHP migration dry runs, transactional failures, matching baselines, and drift rejection.

Commonpub integration tests run in fresh PHP processes to exercise its real first-initialization behavior. They cover file/environment precedence, an already initialized application, empty/zero/embedded-equals passwords, canonical `DB_LOGIN`, existing MySQL settings, preserving and completing config files, repeat initialization, environment-only initialization, pre-config list/help, actual file logging, custom temporary paths, development/production metadata caches, mapping-content cache invalidation, unsafe directory collisions, invalid settings, and real generated-model persistence through shared settings.

## Query guide checks

All **26 PHP snippets** in the current `QUERIES.md` passed syntax parsing on **PHP 8.5.13**. Its complete compound-query class was previously extracted verbatim from Markdown and executed against models scaffolded with `model:create` and generated with `build`. `orm:schema-tool:create` created the owned SQLite schema. Checks covered both joined AND branches, the outer tenant restriction, replacement/clearing, independent clones, and `build --check` after installing the concrete query. Earlier concrete query/repository examples were also executed on PHP 8.5.13 and PHP 8.6.0. All **33 local Markdown file/heading links** across the README, package instructions, documentation, and fixture provenance resolved.

## Compound-condition checks

Protected `bindValue()` and `appendCondition()` extend the existing parameter and condition ownership rather than adding another query engine. Tests exercise generated queries on independently specified checkpoint rows: each OR branch must satisfy both its status and timestamp, and generated tenant filters must work before or after the compound method. They check group replacement/clearing without stale bindings, unique parameter names across both APIs, empty lists, SQL-like bound text, native integer and array enums, mapped immutable timestamps, SQLite microsecond boundaries, expression snapshots, clone/pagination independence, empty-predicate rejection, and unfinished-group guards.

A native MySQL test independently verifies string-array/timestamp conversion, generated filter composition, replacement, cloning, empty lists, and bound SQL-like values. The complete PHP 8.5/MySQL and host non-MySQL suites passed with the counts above. No consuming application was changed to establish these results.

## Generic fixture checks

The large schema fixture is `tests/Fixtures/propel/reference.schema.xml` with source namespace `Example\Legacy\Model`. Its table, column, enum, key, and index definitions remain intact. The full PHP 8.5/MySQL suite and host non-MySQL suite passed again after updating every fixture caller, with the counts recorded above. A case-insensitive content and filename audit found no removed application-name references, including hidden/ignored package files and excluding Git internals.

## Existing-schema and runtime compatibility checks

`tests/Fixtures/propel/reference.mysql.statements.json` retains independent Propel **2.0.1** MySQL DDL. The legacy-schema suite creates its uniquely owned empty database from those statements, then compares commonorm's imported mappings against it. The final comparison is empty. Generating an initial migration and recording its baseline leaves the existing table definition unchanged and adds only the native version record. The baseline drift-refusal test still passes.

The importer now retains required-TIMESTAMP implicit defaults and the supporting index/constraint names that Propel supplies outside explicit XML declarations. Focused tests cover explicit default precedence, nullable timestamps, MySQL driver/vendor context, leftmost primary/ordinary/unique index coverage, explicit foreign-key names, and ordinary/unique name conflicts before partial output. No Propel dependency was added.

Generated-query tests exercise strict and explicit Propel pagination boundaries, navigation windows, root-only DISTINCT, collection identifier windows, page/export independence, filtered/limited deletion, actual removal lifecycle events, and enabled foreign-key restrictions. Native MySQL tests repeat pagination, deletion, and fresh-manager behavior against both commonorm-created and independently created schemas.

Lifecycle tests cover default scope rebinding, explicit default replacement, repository ownership, once-only migration listeners, fresh job identity maps, retained caller connections/transactions, factory customization/failure, real failed-flush recovery without replay, rejection of closed injection, and reset while another project's scope is active. PHP migration dry-run and transactional-failure tests remain in the passing full suite.

The expanded test process retains uniquely namespaced generated PHP classes until exit. PHPUnit now sets a **256 MB test-only memory limit**; the final full PHP 8.5 run used **189 MB**, and the host run used **148.5 MB**. Runtime application memory settings are unchanged. Composer strict validation and whitespace checks passed. These checks required no consuming-application source or configuration changes.

## Delivery limits

Package checks do not establish a consuming application's cutover, browser behavior, or production migrations. The compound-condition and compatibility changes were tested locally and have not been committed or pushed. The generator's supported mapping subset and SQLite differences are documented in `SCHEMA.md`; unsupported generation features fail explicitly. Collection identifier-window pagination requires a single-column root identifier.
