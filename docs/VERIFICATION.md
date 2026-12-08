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
| Baseline before SQLite generated composite identifiers, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **106 tests, 5,760 assertions; all passed** |
| Baseline before SQLite generated composite identifiers, host PHP **8.6.0**, non-MySQL suite | **94 tests, 1,098 assertions; all passed** |
| Focused SQLite generated composite identifier regressions, PHP **8.5.13**, SQLite **3.46.1** | **30 tests, 271 assertions; all passed** |
| Focused generic audit-model MySQL regressions against both schema setups, PHP **8.5.13**, MySQL **8.4.13** | **2 tests, 33 assertions; all passed** |
| Full suite after SQLite generated composite identifiers, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **138 tests, 6,064 assertions; all passed** |
| Full non-MySQL suite after SQLite generated composite identifiers, host PHP **8.6.0** | **124 tests, 1,369 assertions; all passed** |
| Baseline at `a59302a` before comparison-validation fixes, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **138 tests, 6,064 assertions; all passed** |
| Baseline at `a59302a`, host PHP **8.6.0**, non-MySQL suite | **124 tests, 1,369 assertions; all passed** |
| Focused comparison-validation regressions, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **40 tests, 379 assertions; all passed** |
| Focused comparison-validation regressions, host PHP **8.6.0**, SQLite | **38 tests, 298 assertions; all passed** |
| Full suite after comparison-validation fixes, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **178 tests, 6,443 assertions; all passed** |
| Full non-MySQL suite after comparison-validation fixes, host PHP **8.6.0** | **162 tests, 1,667 assertions; all passed** |
| Additional isolated local MySQL image during development | **3 native MySQL tests, 2,306 assertions; passed** |
| Composer manifest and lock validation | `composer validate --strict` passed |
| Separate Composer consumer with runtime dependencies only, host PHP **8.6.0** | Installed commonorm through a path repository and commonpub from its VCS main revision; list/help worked before config; generated CLI proxy and model; created/validated schema; saved and queried a row; commonpub logging and freshness check passed |
| Second Composer consumer with symlinked commonpub checkout, host PHP **8.6.0** | Independently initialized config; generated model and schema; repository round trip, log output, and freshness check passed with the actual commonpub source location outside the consumer |

Locked core dependencies include Doctrine ORM **3.8.0**, DBAL **4.6.0**, Migrations **3.10.0**, Data Fixtures **2.3.0**, Symfony Console/Cache **8.2.0**, PHPUnit **12.5.48**, and commonpub **dev-main at `2f896f2c9e1e26be75952586a29e6b19d8f68e6a`**. Commonpub supplies Monolog **3.13.0**.

The complete retained source schema has **60 tables, 548 columns, 72 ordinal enum columns, 51 foreign keys, 123 explicit indexes, and 3 unique constraints**. Tests check imported definitions, actual metadata loading, actual SQLite schema creation, and MySQL physical introspection. Fresh schemas produce empty follow-up comparisons.

Behavior checks include all comparison operators, null/empty-list behavior, bound text, enum labels and stored ordinals, invalid stored values, date precision, pagination/export independence, cloned searches, named OR-group replacement, repository type rejection/caching, owning and derived-key associations, composite identifiers, custom factory use, regeneration ownership, timestamp collision protection, fixtures, SQL migration reversal, PHP migration dry runs, transactional failures, matching baselines, and drift rejection.

Commonpub integration tests run in fresh PHP processes to exercise its real first-initialization behavior. They cover file/environment precedence, an already initialized application, empty/zero/embedded-equals passwords, canonical `DB_LOGIN`, existing MySQL settings, preserving and completing config files, repeat initialization, environment-only initialization, pre-config list/help, actual file logging, custom temporary paths, development/production metadata caches, mapping-content cache invalidation, unsafe directory collisions, invalid settings, and real generated-model persistence through shared settings.

## Query guide checks

All **27 PHP snippets** in the current `QUERIES.md` passed syntax parsing on **PHP 8.5.13**. Its complete compound-query class was previously extracted verbatim from Markdown and executed against models scaffolded with `model:create` and generated with `build`. `orm:schema-tool:create` created the owned SQLite schema. Checks covered both joined AND branches, the outer tenant restriction, replacement/clearing, independent clones, and `build --check` after installing the concrete query. Earlier concrete query/repository examples were also executed on PHP 8.5.13 and PHP 8.6.0. All **39 local Markdown file/heading links** across the README, package instructions, documentation, and fixture provenance resolved.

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

The expanded test process retains uniquely namespaced generated PHP classes until exit. PHPUnit sets a **256 MB test-only memory limit**; the latest full PHP 8.5 run used **213 MB**, and the host run used **152.5 MB**. Runtime application memory settings are unchanged. Composer strict validation and whitespace checks passed. These checks required no consuming-application source or configuration changes.

## SQLite generated composite identifiers

The baseline, focused regressions, and complete suites passed with the exact results above. The focused audit-model regressions first reproduced the rejected insert against independent legacy SQL and both public schema creation paths before the implementation was changed. All tested model/query/repository PHP is generated through `build`; schema and migration tests execute the real CLI commands.

Independent legacy DDL supports native identity insertion even without the target's composite unique index. Tests require that missing index to appear in `migrations:diff`, verify generation does not apply it, execute the reviewed migration, and then require empty follow-up diffs. The same complete-pair foreign-key tests run against freshly created tables, initial migrations, and upgraded legacy tables. They reference `(id, file_id)` and reject an existing ID paired with the wrong file. Parent deletion restrictions and enabled foreign-key checks remain active.

Regressions cover distinct populated IDs on repeated inserts, immutable timestamp conversion, complete-identifier reads/updates/removal, identifier order, required non-generated components, explicit IDs, native sequence advancement, and non-reuse of committed IDs after deletion. A legacy `INTEGER PRIMARY KEY` variant without `AUTOINCREMENT` separately establishes insertion compatibility without claiming the stronger non-reuse policy. Existing full-pair unique indexes are retained, conflicting names are rejected, and invalid generated-field configurations fail before generated source is rewritten.

Caller transaction tests prove the generated DBAL insert does not commit or replace the connection. PHP data-migration tests prove dry runs skip this insertion and failures roll back both audit rows and version history on the runner's connection. The original PHP object retains an assigned ID after rollback and must be discarded.

The former package SQLite composite-key layout is upgraded by a native generated migration while retaining existing IDs. A second fixture with reused IDs across files rejects that conversion transactionally, leaves its version pending, and retains both original rows and the original primary key without renumbering. MySQL tests independently retain the physical composite primary key, native generation, full-pair foreign keys, explicit repeated IDs across different files, and caller rollback in both database setups.

All **33 PHP documentation snippets** across the README and guides parsed on PHP **8.5.13**. The audit save/read/remove example from `SCHEMA.md` was also executed verbatim against models generated from its documented fields, with successful ID assignment, removal, `build --check`, and an empty follow-up schema diff. Fixture provenance and remaining SQLite limits are documented in `tests/Fixtures/audit/README.md` and `SCHEMA.md`.

## Comparison validation

Work started from the clean `a59302a4e2f59400ea18e0beaca90cf82f8fc7b5` revision. Both baseline commands passed before changes. The new generic fixture maps an assigned BIGINT ID, whose generated `int|string` filter accepts both individual representations. Regressions first reproduced orphaned bindings from mixed lists and accepted numeric pattern operands before the shared implementation was changed.

`addFilter()` now validates all list members before binding any of them. `LIKE` and `NOT_LIKE` reject non-string operands before binding. The implementation remains in the existing shared method. It adds no consumer overrides, dependency, or separate validator abstraction, and generated field guards/signatures remain unchanged.

SQLite regressions cover both membership operators with invalid second/third members, direct shared checks for late null/nested/float values, retained outer predicates and bindings, unchanged parameter numbering, execution/counting/cloning after rejection, homogeneous integer/string lists, and valid subsequent filters. Group tests cover active and completed groups, rejection while explicitly replacing a group, an otherwise empty group, independent clones, replacement, and clearing without obsolete parameters. Pattern tests reject numeric operands through generated BIGINT filters and non-string operands through the shared boundary, while preserving valid numeric strings, empty patterns, and percent/underscore behavior.

Native MySQL parity tests run the generic generated BIGINT model through both package-created and independently created database setups. They check membership rejection, surviving parameters, parameter numbering, subsequent valid filters, active groups, cloning, replacement/clearing, numeric pattern rejection, and valid wildcard execution. All fixture bases come from `build`, and MySQL checks also require `build --check` to remain clean.

The focused and full results are recorded above. All **34 PHP documentation snippets** across the README and guides parsed on PHP **8.5.13**. The new rejected-filter example was executed verbatim with its documented imports and a generated BIGINT mapping; the retained predicate, execution, count, clone, valid subsequent filter, and generation freshness checks passed. This guarantee applies to an individual filter call. It does not undo an earlier explicit group opening/replacement or close an unfinished group. DBAL value conversion and database execution failures remain their existing boundaries.

## Delivery limits

Package checks do not establish a consuming application's cutover, browser behavior, or production migrations. The comparison-validation changes remain uncommitted on `codex/comparison-validation`, based on `a59302a`. Existing consuming repositories were not edited. SQLite requires global uniqueness of the generated integer; initial DBAL inserts require reloading before ORM-managed updates/removal. Legacy tables retain their native ID reuse policy, and DBAL does not distinguish the `AUTOINCREMENT` keyword during schema introspection. Review actual DDL where non-reuse is required. The generator's supported mapping subset and other SQLite differences are documented in `SCHEMA.md`; unsupported generation features fail explicitly. Collection identifier-window pagination still requires a single-column root identifier.
