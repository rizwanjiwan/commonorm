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
| Additional isolated local MySQL image during development | **3 native MySQL tests, 2,306 assertions; passed** |
| Composer manifest and lock validation | `composer validate --strict` passed |
| Separate Composer consumer with runtime dependencies only, host PHP **8.6.0** | Installed commonorm through a path repository and commonpub from its VCS main revision; list/help worked before config; generated CLI proxy and model; created/validated schema; saved and queried a row; commonpub logging and freshness check passed |
| Second Composer consumer with symlinked commonpub checkout, host PHP **8.6.0** | Independently initialized config; generated model and schema; repository round trip, log output, and freshness check passed with the actual commonpub source location outside the consumer |

Locked core dependencies include Doctrine ORM **3.8.0**, DBAL **4.6.0**, Migrations **3.10.0**, Data Fixtures **2.3.0**, Symfony Console/Cache **8.2.0**, PHPUnit **12.5.48**, and commonpub **dev-main at `2f896f2c9e1e26be75952586a29e6b19d8f68e6a`**. Commonpub supplies Monolog **3.13.0**.

The complete retained source schema has **60 tables, 548 columns, 72 ordinal enum columns, 51 foreign keys, 123 explicit indexes, and 3 unique constraints**. Tests check imported definitions, actual metadata loading, actual SQLite schema creation, and MySQL physical introspection. Fresh schemas produce empty follow-up comparisons.

Behavior checks include all comparison operators, null/empty-list behavior, bound text, enum labels and stored ordinals, invalid stored values, date precision, pagination/export independence, cloned searches, named OR-group replacement, repository type rejection/caching, owning and derived-key associations, composite identifiers, custom factory use, regeneration ownership, timestamp collision protection, fixtures, SQL migration reversal, PHP migration dry runs, transactional failures, matching baselines, and drift rejection.

Commonpub integration tests run in fresh PHP processes to exercise its real first-initialization behavior. They cover file/environment precedence, an already initialized application, empty/zero/embedded-equals passwords, canonical `DB_LOGIN`, existing MySQL settings, preserving and completing config files, repeat initialization, environment-only initialization, pre-config list/help, actual file logging, custom temporary paths, development/production metadata caches, mapping-content cache invalidation, unsafe directory collisions, invalid settings, and real generated-model persistence through shared settings.

## Query guide checks

All **19 PHP snippets** in `QUERIES.md` passed syntax parsing. The documented concrete query and repository methods were extracted from Markdown and executed with generated models on **PHP 8.5.13 and PHP 8.6.0**, using owned SQLite schemas. Checks covered AND/OR composition, replacing/clearing groups, comparisons, dates, cloning, pagination, owning joins, custom DQL retained across later filters, parameterized native SQL, and preservation of concrete methods after regeneration. All **24 local Markdown file/heading links** across the README, package instructions, and documentation resolved.

## Generic fixture checks

The large schema fixture is `tests/Fixtures/propel/reference.schema.xml` with source namespace `Example\Legacy\Model`. Its table, column, enum, key, and index definitions remain intact. The full PHP 8.5/MySQL suite and host non-MySQL suite passed again after updating every fixture caller, with the counts recorded above. A case-insensitive content and filename audit found no removed application-name references, including hidden/ignored package files and excluding Git internals.

## Delivery limits

No consuming-application integration, browser review, production database migration, package publication, commit, or push was performed. Git was initialized for the new package with no commits. The generator's supported mapping subset and SQLite differences are documented in `SCHEMA.md`; unsupported generation features fail explicitly.
