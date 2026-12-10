# Verification record

Verified through **2026-12-09**. This records reusable package behavior. Consuming applications require their own integration checks.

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
| Baseline at `74098bd` before expanded Propel import support, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **178 tests, 6,443 assertions; all passed** |
| Baseline at `74098bd`, host PHP **8.6.0**, non-MySQL suite | **162 tests, 1,667 assertions; all passed** |
| Focused vendor/type/FULLTEXT/junction regressions, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **24 tests, 233 assertions; all passed** |
| Focused extended import regressions, host PHP **8.6.0**, SQLite | **20 tests, 89 assertions; all passed** |
| Full suite after expanded Propel import support, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **202 tests, 6,676 assertions; all passed** |
| Full non-MySQL suite after expanded Propel import support, host PHP **8.6.0** | **182 tests, 1,756 assertions; all passed** |
| Baseline before physical integer override correction, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **202 tests, 6,676 assertions; all passed** |
| Baseline before physical integer override correction, host PHP **8.6.0**, non-MySQL suite | **182 tests, 1,756 assertions; all passed** |
| Focused integer override/lowercase enum regressions, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **34 tests, 368 assertions; all passed** |
| Focused expanded import regressions, host PHP **8.6.0**, SQLite | **30 tests, 180 assertions; all passed** |
| Full suite after physical integer override correction, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **216 tests, 6,955 assertions; all passed** |
| Full non-MySQL suite after physical integer override correction, host PHP **8.6.0** | **192 tests, 1,847 assertions; all passed** |
| Baseline at `ce21dad` before report source-name correction, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **216 tests, 6,955 assertions; all passed** |
| Baseline at `ce21dad`, host PHP **8.6.0**, non-MySQL suite | **192 tests, 1,847 assertions; all passed** |
| Focused report/import regressions, PHP **8.5.13** | **13 tests, 134 assertions; all passed** |
| Focused report/import regressions, host PHP **8.6.0** | **13 tests, 134 assertions; all passed** |
| Full suite after report source-name correction, PHP **8.5.13**, SQLite **3.46.1** and MySQL **8.4.13** | **224 tests, 7,075 assertions; all passed** |
| Full non-MySQL suite after report source-name correction, host PHP **8.6.0** | **200 tests, 1,967 assertions; all passed** |
| Full suite after shared MySQL SSL support, PHP **8.5.13**, SQLite and MySQL **8.4.13** | **234 tests, 7,109 assertions; all passed** |
| Full non-MySQL suite after shared MySQL SSL support, host PHP **8.6.0** | **206 tests, 1,986 assertions; all passed** |
| Focused client-certificate TLS regressions, PHP **8.5.13**, MySQL **8.4.13** | **4 tests, 15 assertions; all passed** |
| Additional isolated local MySQL image during development | **3 native MySQL tests, 2,306 assertions; passed** |
| Composer manifest and lock validation | `composer validate --strict` passed |
| Separate Composer consumer with runtime dependencies only, host PHP **8.6.0** | Installed commonorm through a path repository and commonpub from its VCS main revision; list/help worked before config; generated CLI proxy and model; created/validated schema; saved and queried a row; commonpub logging and freshness check passed |
| Second Composer consumer with symlinked commonpub checkout, host PHP **8.6.0** | Independently initialized config; generated model and schema; repository round trip, log output, and freshness check passed with the actual commonpub source location outside the consumer |

Locked core dependencies include Doctrine ORM **3.8.0**, DBAL **4.6.0**, Migrations **3.10.0**, Data Fixtures **2.3.0**, Symfony Console/Cache **8.2.0**, PHPUnit **12.5.48**, and commonpub **dev-main at `2f896f2c9e1e26be75952586a29e6b19d8f68e6a`**. Commonpub supplies Monolog **3.13.0**.

The complete retained source schema has **60 tables, 548 columns, 72 ordinal enum columns, 51 foreign keys, 123 explicit indexes, and 3 unique constraints**. Tests check imported definitions, actual metadata loading, actual SQLite schema creation, and MySQL physical introspection. Fresh schemas produce empty follow-up comparisons.

Behavior checks include all comparison operators, null/empty-list behavior, bound text, enum labels and stored ordinals, invalid stored values, date precision, pagination/export independence, cloned searches, named OR-group replacement, repository type rejection/caching, owning and derived-key associations, composite identifiers, custom factory use, regeneration ownership, timestamp collision protection, fixtures, SQL migration reversal, PHP migration dry runs, transactional failures, matching baselines, and drift rejection.

Commonpub integration tests run in fresh PHP processes to exercise its real first-initialization behavior. They cover file/environment precedence, an already initialized application, empty/zero/embedded-equals passwords, canonical `DB_LOGIN`, existing MySQL settings, preserving and completing config files, repeat initialization, environment-only initialization, pre-config list/help, actual file logging, custom temporary paths, development/production metadata caches, mapping-content cache invalidation, unsafe directory collisions, invalid settings, and real generated-model persistence through shared settings.

## MySQL SSL checks

The full existing baseline passed before changes: 224 tests/7,075 assertions on
PHP 8.5.13/MySQL 8.4.13, and 200 tests/1,967 assertions on host PHP 8.6.0 without
the MySQL group. The new file/environment configuration tests first reproduced
missing SSL options. They now cover relative/absolute certificate paths, explicit
and default verification, invalid boolean values, blank local settings, and
initialization/generation before deployment-only certificate files exist.

The Compose environment generates short-lived CA, server, and client certificates
in its own volume. Native regressions create only uniquely named test databases
and accounts, requiring X509 client authentication. They verify a nonempty negotiated
cipher and TLS version, generated-model persistence, schema validation, initial
migration generation, and baselining without replaying schema SQL. Explicitly
disabled server verification retains TLS for consumers preserving that setting.
Missing client authentication, missing certificate files, and an untrusted server
certificate all fail. No production certificates or application databases were used.

Use `docker compose down --volumes` after verification to remove the test certificate
volume. Repeated runs retain the CA already loaded by the running test server;
expired certificates stop setup with a cleanup instruction instead of being replaced
under that server. These tests verify the package's connection behavior, not a
particular deployment's certificate paths, permissions, or negotiated TLS session.

## Query guide checks

All **27 PHP snippets** in the earlier `QUERIES.md` revision passed syntax parsing on **PHP 8.5.13**. Its complete compound-query class was previously extracted verbatim from Markdown and executed against models scaffolded with `model:create` and generated with `build`. `orm:schema-tool:create` created the owned SQLite schema. Checks covered both joined AND branches, the outer tenant restriction, replacement/clearing, independent clones, and `build --check` after installing the concrete query. Earlier concrete query/repository examples were also executed on PHP 8.5.13 and PHP 8.6.0. All **42 local Markdown file/heading links** across the README, package instructions, documentation, and fixture provenance resolved.

## Scalar existence checks

Before the existence-query change, `composer test -- --exclude-group mysql` passed **238 tests / 2,332 assertions** on host PHP **8.6.0**. New independent regression fixtures first reproduced entity hydration and full-column selection in the old `findOne()` implementation.

After the change, the same host command passed **257 tests / 2,780 assertions**, using SQLite **3.54.1**. The opted-in MySQL existence tests passed **18 tests / 444 assertions** on PHP **8.5.13** and MySQL **8.4.13**. The complete documented `docker compose run --build --rm php` passed **329 tests / 8,703 assertions** on PHP **8.5.13**, SQLite **3.46.1**, and MySQL **8.4.13**. PHPUnit was **12.5.48**. The existing **384 MB test-only memory limit** was unchanged; the full Docker run used **289 MB**, and the host run used **171 MB**. Composer strict validation and whitespace checks passed.

The existence regressions compare results with `findOne()` before clearing the identity map. Each valid existence call must then execute exactly one SELECT, select only scalar identifier columns, return at most one row, leave no managed entities, and dispatch no `postLoad` event. Coverage includes zero identifiers, true/false results, fetched and nullable associations, duplicate-producing joins, ordinary/distinct/collection offset boundaries, composite and nested derived identifiers, enum/date list conversion, named-group replacement, independent clones, source-query preservation, and the existing unfinished-group failure before SQL. Existing compound-query tests additionally exercise scalar existence over joined AND branches inside a named OR group.

The tests use generated package fixtures and uniquely owned `commonorm_test_...` MySQL databases. No package test databases remained after validation. These results do not establish consuming-application integration or deployment.

## Compound-condition checks

Protected `bindValue()` and `appendCondition()` extend the existing parameter and condition ownership rather than adding another query engine. Tests exercise generated queries on independently specified checkpoint rows: each OR branch must satisfy both its status and timestamp, and generated tenant filters must work before or after the compound method. They check group replacement/clearing without stale bindings, unique parameter names across both APIs, empty lists, SQL-like bound text, native integer and array enums, mapped immutable timestamps, SQLite microsecond boundaries, expression snapshots, clone/pagination independence, empty-predicate rejection, and unfinished-group guards.

A native MySQL test independently verifies string-array/timestamp conversion, generated filter composition, replacement, cloning, empty lists, and bound SQL-like values. The complete PHP 8.5/MySQL and host non-MySQL suites passed with the counts above. No consuming application was changed to establish these results.

## Generic fixture checks

The large schema fixture is `tests/Fixtures/propel/reference.schema.xml` with source namespace `Example\Legacy\Model`. Its table, column, enum, key, and index definitions remain intact. The full PHP 8.5/MySQL suite and host non-MySQL suite passed again after updating every fixture caller, with the counts recorded above. A case-insensitive content and filename audit found no removed application-name references, including hidden/ignored package files and excluding Git internals.

## Existing-schema and runtime compatibility checks

`tests/Fixtures/propel/reference.mysql.statements.json` retains independent Propel **2.0.1** MySQL DDL. The legacy-schema suite creates its uniquely owned empty database from those statements, then compares commonorm's imported mappings against it. The final comparison is empty. Generating an initial migration and recording its baseline leaves the existing table definition unchanged and adds only the native version record. The baseline drift-refusal test still passes.

The generated Propel 2.0.1 DDL establishes agreement with that generator; it does not establish compatibility with a database created by older migrations. Its source fixture now declares the timestamp defaults explicitly while the retained SQL remains unchanged. The importer no longer infers temporal defaults from requiredness. It accepts explicit physical DATETIME/TIMESTAMP overrides and reports unverified logical TIMESTAMP storage and missing temporal defaults. Focused tests cover driver/vendor contexts, explicit default preservation, leftmost primary/ordinary/unique index coverage, explicit foreign-key names, and ordinary/unique name conflicts before partial output. No Propel dependency was added.

`temporal-legacy.mysql.sql` separately freezes mixed-storage historical shapes using generic names. The nullable DATETIME and required DATETIME without a default reproduce the supplied legacy definitions; the TIMESTAMP cases guard mixed storage. This fixture is hand-authored SQL, not a new Propel render or a claimed full production export. Native tests require empty schema differences for reconciled mappings, inspect physical types/nullability/defaults, then prove that an incorrect temporal mapping blocks baseline recording without changing the table. SQLite tests cover immutable generated APIs, nullable values, timestamp microseconds, and empty follow-up differences. Consumer mapping reconciliation and production validation remain separate work.

Temporal correction verification used PHPUnit **12.5.48**. The pre-change host baseline passed **230 tests / 2,261 assertions** on PHP **8.6.0**. After the correction, `composer test -- --exclude-group mysql` passed **235 tests / 2,306 assertions** on that host. The documented `docker compose run --build --rm php` passed **289 tests / 7,775 assertions** on PHP **8.5.13** and MySQL **8.4.13**, using uniquely owned test databases. Composer strict validation and whitespace checks passed. Unsupported temporal precision/modifiers remain explicit import errors. These package results do not establish consumer mapping parity, production validation, or deployment.

Generated-query tests exercise strict and explicit Propel pagination boundaries, navigation windows, root-only DISTINCT, collection identifier windows, page/export independence, filtered/limited deletion, actual removal lifecycle events, and enabled foreign-key restrictions. Native MySQL tests repeat pagination, deletion, and fresh-manager behavior against both commonorm-created and independently created schemas.

Lifecycle tests cover default scope rebinding, explicit default replacement, repository ownership, once-only migration listeners, fresh job identity maps, retained caller connections/transactions, factory customization/failure, real failed-flush recovery without replay, rejection of closed injection, and reset while another project's scope is active. PHP migration dry-run and transactional-failure tests remain in the passing full suite.

The expanded test process retains uniquely namespaced generated PHP classes until exit. PHPUnit sets a **384 MB test-only memory limit**; the latest full PHP 8.5 run used **257 MB**, and the host run used **154.5 MB**. The first full run with the additional native integer-override cases exhausted the previous 256 MB limit; the complete documented command passed after increasing that test allowance. Runtime application memory settings are unchanged. Composer strict validation and whitespace checks passed. These checks required no consuming-application source or configuration changes.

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

## Expanded Propel import support

Work started from clean revision `74098bd72d74f5789fb36575a320627a537fe32d`. Baselines passed before changes. The new generic schema first reproduced database vendor, SQL spelling, lowercase type, table-level FULLTEXT, and junction-metadata rejections. The implementation remains in the existing importer and emits standard Doctrine XML using existing DBAL types.

Focused tests cover database-level MySQL defaults, per-key table overrides, inherited MySQL source context, supported integer display-width forms, signed/unsigned FLOAT, native FLOAT precision selection, and consistent lowercase defaults/enum/text handling. Table-level FULLTEXT hints are accepted with import-report and logger explanations while ordinary/composite/unique/implicit foreign-key indexes retain their actual types. Unsupported vendor keys, index kinds, FULLTEXT unique constraints, malformed attributes, unsafe SQL, unsupported modifiers, and invalid junction flags still fail before partial mappings or reports are written.

`compatibility.mysql.statements.json` was rendered independently by upstream Propel **2.0.1**. Native MySQL tests compare imported targets against those existing tables and against tables created with commonorm's schema command. They require empty diffs, inspect actual FLOAT and unsigned declarations, retain table options and multi-column index order, execute a real FULLTEXT search, and exercise generated junction entities with defaults, duplicate-pair rejection, enabled foreign keys, typed reads, and removal. All fixture bases come from `build`; freshness checks pass. SQLite tests verify the same generated API and its explicit ordinary-index substitution.

Read-only checks on two external reference schemas passed import, generation, `build --check`, actual SQLite schema creation, mapping validation, and empty follow-up diffs under PHP **8.5.13**: **35 tables/repositories** and **91 tables/repositories**. Source files were mounted read-only and their hashes remained unchanged during each check. An earlier probe correctly rejected a misspelled type attribute; after that source was corrected externally, the latest original-file check passed without temporary corrections. The importer continues to reject misspelled attributes. These checks did not connect to consuming-application databases.

The documented database-vendor XML example was executed verbatim through the public import/build/schema commands, with inherited values, the table override, generation freshness, and an empty follow-up diff verified. All **34 PHP documentation snippets** parsed on PHP **8.5.13**, and **42 local Markdown links** resolved. An initial Docker image-builder timeout was followed by successful focused verification and a successful retry of the complete documented `docker compose run --build --rm php` command. Exact test results and memory limits appear above.

## Physical integer overrides and lowercase enum regressions

Before this correction, both baselines passed with the previously approved import compatibility changes present. Four generic numeric declaration cases and two generated-model tests reproduced rejection of valid integer overrides. The importer now selects the existing DBAL `integer` or `bigint` type from a supported explicit INT/BIGINT declaration for logical INTEGER/BIGINT columns. It retains unsignedness and uses that same type for generated scalar signatures. Unrelated type-family overrides and unsupported SQL modifiers remain rejected before partial output.

`numeric-overrides.schema.xml` and its independently rendered upstream Propel **2.0.1** MySQL SQL cover both override directions, signed INT defaults, generated identifiers, and an owning foreign key whose source and target have different logical types but identical physical INT storage. Native tests execute both independent DDL and commonorm schema commands, inspect actual widths/signedness, retain enabled foreign keys, exercise the full unsigned INT range and an unsigned BIGINT beyond PHP's integer range, and require empty follow-up diffs. All generated PHP comes from the public build command; no generated outputs are edited by hand.

Dedicated lowercase/mixed-case enum regressions check exact labels and constants, all three zero-based ordinals, both default attributes, defaults at ordinals 0/1/2, nullable columns with and without defaults, label rejection, generated setters/filters, persistence/reload, and native NOT NULL enforcement. Type casing does not change enum label spelling. Existing lowercase type and numeric display-width support remains covered.

Read-only original-schema checks passed under PHP **8.5.13** for four additional references: **8, 14, 26, and 9 tables/repositories**. Each passed import, generation, `build --check`, actual SQLite schema creation/validation, and empty follow-up diffs. Inputs were mounted read-only and retained their hashes. The supplied database-free reproduction also generated all **26 models**, passed freshness, and rendered the overridden identifier as **INT UNSIGNED**. These checks used no consuming-application database or source/configuration changes.

The focused and full results appear above. All **34 PHP documentation snippets** passed PHP **8.5.13** syntax checking; standalone method examples were placed inside a temporary class for parsing. All **42 local Markdown file/heading links** resolved. The complete suite required the documented test-only memory allowance adjustment; no runtime schema, comparison, query, or generator workaround was added.

## Propel report source model names

Work started from clean revision `ce21dad09a200d49d31f2af00bc00cc09ba768ad`. Both baselines passed before implementation. The first full baseline was interrupted by early test-container cleanup; a complete rerun passed before source changes. Eight new CLI cases first reproduced the missing source class name in the report.

The report now derives an omitted `phpName` from Propel's default underscore rule and qualifies it with the source namespace when present. Each underscore-separated word is capitalized after lowercasing, while explicit `phpName` spelling remains intact. An absent source namespace produces an unqualified class name. This source identity is independent of target `--rename` choices. Existing target mappings and generated names keep their original behavior.

Generic regressions cover namespaced/unqualified sources, implicit/explicit underscore naming, missing/explicit `phpName`, mixed-case table words, and target renames. They assert complete report rows, standard XML model names, generated concrete files, and `build --check`. The implementation stays in the existing report loop with no new dependency, naming abstraction, schema adjustment, or manually edited generated output.

A PHP **8.5.13** read-only check imported the original **91-table** reference schema into a temporary project. It verified the three reported missing class names while independently renaming one target model, generated the complete model set, created/validated SQLite, passed freshness, and required an empty follow-up diff. The source was mounted read-only and retained its hash. No consuming-application database, source, or configuration was changed. Native MySQL coverage comes from the passing package suite, not this external SQLite check.

Focused and full results appear above. Composer strict validation and whitespace checks passed, and **42 local Markdown file/heading links** resolved. The migration guide documents both report columns with a generic rename example.

## Delivery limits

Package checks do not establish a consuming application's cutover, browser behavior, or production migrations. The report source-name changes remain uncommitted on `codex/propel-report-model-names`, based on `ce21dad`. Earlier importer compatibility fixes are included in that baseline revision. Existing consuming repositories were not edited. SQLite requires global uniqueness of the generated integer; initial DBAL inserts require reloading before ORM-managed updates/removal. Legacy tables retain their native ID reuse policy, and DBAL does not distinguish the `AUTOINCREMENT` keyword during schema introspection. Review actual DDL where non-reuse is required. The generator's supported mapping subset and other SQLite differences are documented in `SCHEMA.md`; unsupported generation features fail explicitly. Collection identifier-window pagination still requires a single-column root identifier.

## Association-based identifier references (2026-12-09)

The independent `Owner`, `Profile`, `Detail`, and `Entry` XML fixtures reproduce the cold-manager scalar-setter failure after ORM fixture persistence, flush, and clear. Before the runtime fix, all six integer/smallint/string/GUID/BIGINT cases raised `TypeError` in Doctrine's native proxy identifier assignment. A separate direct `EntityManager::getReference(Profile::class, 17)` probe reproduces the same failure on ORM **3.8.0**, without going through a generated scalar setter.

| Check | Result |
| --- | --- |
| Baseline, host PHP **8.6.0**, non-MySQL suite | **206 tests, 1,986 assertions; passed** |
| Baseline, Docker PHP **8.5.13**, SQLite and MySQL **8.4.13** | **234 tests, 7,109 assertions; passed** |
| Full non-MySQL suite after reference handling and warm-proxy coverage, host PHP **8.6.0** | **230 tests, 2,261 assertions; passed** |
| Full Docker suite after reference handling and warm-proxy coverage, PHP **8.5.13**, SQLite **3.46.1**, MySQL **8.4.13**, ORM **3.8.0** | **282 tests, 7,659 assertions; passed** |
| Final focused SQLite/MySQL reference suite after strengthening deeper fixture creation to use ORM persistence, PHP **8.5.13** | **48 tests, 550 assertions; passed** |
| Generation freshness after both one-level and deeper reference/persistence round trips, all six identifier cases, both databases | **Passed** |
| PHP syntax for changed library/test files and all **3** new PHP guide snippets; relative links in changed guides; `git diff --check` | **Passed** |

The package test memory limit remains **384M**. Full-suite observed memory was **161 MB** on the host and **265 MB** in Docker; the final focused Docker suite used **38 MB**. PHP **8.5.4** was not available in this environment; no result is claimed on that exact patch version.

The tests verify cold and warm managers, native lazy objects, already hydrated but uninitialized derived proxies, explicit manager injection without rebinding scope, null assignment without bootstrap, closed-manager rejection, stable identity, generated scalar getter/setter round trips, child persistence/reload, missing parents, unchanged associations after lookup failure, ordinary zero-query references, actual query counts, enabled foreign keys, and the case where a row is deleted after its proxy entered the identity map. Only unique opted-in `commonorm_test_...` databases are created/dropped.

Existing two-level derived parents resolve and accept persisted children; fetch-joined child reload passes across the full identifier matrix on both databases. The final fixture also proves staged ORM creation of those parent rows. A separate cold lazy-reload probe still fails inside Doctrine 3.8.0 `UnitOfWork` with `Object of class ...Owner could not be converted to string`; this remains an upstream limit, not a passing lazy-reload claim. See [reference behavior and consumer steps](REFERENCES.md) for the supported fetch-joined path and upstream issue/fix links.

No consuming application source, schema, configuration, or database was changed. The birthday column remains a string. Package changes are uncommitted on `codex/association-id-references`; this record does not claim publication, application integration, or deployment.

## Batch primary-key lookup results, issue #7 (2026-12-09)

Work started from clean revision `dfb569c02a2162846c74d2e00b2714e2cf1143ea`.
Both existing baselines passed before source changes. The first eight new
mixed-result cases reproduced the missing generated `findPks()` method.
Implementation remains in the same checkout on `codex/batch-primary-key-lookups`.

| Check | Result |
| --- | --- |
| Baseline, host PHP **8.6.0**, non-MySQL suite | **317 tests, 3,376 assertions; passed** |
| Baseline, Docker PHP **8.5.13**, SQLite and MySQL | **450 tests, 9,907 assertions; passed** |
| Final focused SQLite batch suite, PHP **8.6.0** | **36 tests, 678 assertions; passed** |
| Final focused MySQL batch suite, PHP **8.5.13** | **38 tests, 707 assertions; passed** |
| Final full non-MySQL suite, PHP **8.6.0**, SQLite **3.54.1** | **353 tests, 4,054 assertions; passed** |
| Final full Docker suite, PHP **8.5.13**, SQLite **3.46.1**, MySQL **8.4.13** | **524 tests, 11,292 assertions; passed** |
| All **45 PHP documentation snippets** in changed guides, parsed as programs or class members | **Passed on PHP 8.6.0 and 8.5.13** |

Installed versions were Doctrine ORM **3.8.0**, DBAL **4.6.0**, and PHPUnit
**12.5.48**. The full suites used **199 MB** on the host and **341 MB** in Docker,
within the existing **384M** package-test memory limit.

Independent standard XML fixtures cover assigned integer/SMALLINT/TINYINT keys,
strings with significant leading zeros, GUIDs, signed BIGINTs, and two levels of
association-derived identity. Native MySQL checks additionally distinguish
adjacent unsigned BIGINTs above `PHP_INT_MAX` and collation aliases across query
chunks. Query observations verify 899/900/901/1801-key boundaries, deduplication
before chunking, bounded expanded parameters, request/result ordering, empty
requests without connection access, and result reads without further SQL.

Behavior checks distinguish requested hits, requested misses, and unrequested
keys; reject complete invalid inputs before SQL; preserve managed instances and
unflushed values; exclude pending inserts; and retain immutable membership
through later inserts, manager clearing/replacement, and new jobs. A deterministic
post-load fixture insert verifies that a row appearing between selection and the
collation check does not alter the original membership or raise a false spelling
error. Regeneration checks refresh only bases, preserve concrete files, and
require an unchanged follow-up `build --check`.

Composite and unsupported key batches reject explicitly. Text keys use stored
spelling; a partially matched text chunk can need one additional bounded scalar
SELECT to detect collation aliases. Batch selection can requery managed hits,
and separate chunks do not establish an atomic database snapshot. Result objects
carry no connection/manager reference or shared absence cache; deliberately
retained old results keep their original membership and entity references.

Only explicitly opted-in unique `commonorm_test_...` MySQL databases were created
and dropped. No consuming application source, configuration, or database was
changed. These are package checks, without application integration or deployment
claims. Changes remain uncommitted.

## Deferred persistence and bounded imports, issue #6 (2026-12-09)

Work started from clean revision `21c3e41` in the existing checkout. The approved
implementation is on `codex/deferred-persistence`. Both existing baselines ran
before changes.

| Check | Result |
| --- | --- |
| Baseline, host PHP **8.6.0**, non-MySQL suite | **392 tests, 8,883 assertions; passed** |
| Baseline, Docker PHP **8.5.13**, SQLite **3.46.1**, MySQL **8.4.13** | **604 tests, 20,966 assertions; no failures, 1 skip** |
| Focused SQLite persistence contracts, PHP **8.6.0** | **18 tests, 195 assertions; passed** |
| Focused SQLite/MySQL persistence contracts, PHP **8.5.13** | **36 tests, 390 assertions; passed** |
| Final full non-MySQL suite, PHP **8.6.0**, SQLite **3.54.1** | **410 tests, 9,078 assertions; passed** |
| Final full Docker suite, PHP **8.5.13**, SQLite **3.46.1**, MySQL **8.4.13** | **640 tests, 21,356 assertions; no failures, 1 skip** |
| All **53 PHP snippets** in the changed guides, parsed as programs or class members | **Passed on PHP 8.6.0 and 8.5.13** |
| Changed PHP syntax, relative documentation link paths, and `git diff --check` | **Passed** |

Installed versions were Doctrine ORM **3.8.0**, DBAL **4.6.0**, and PHPUnit
**12.5.48**. Final full-suite observed memory was **213 MB** on the host and
**369 MB** in Docker, within the existing **384M** package-test limit. PHP 8.5
compatibility was tested on **8.5.13**; no other 8.5 patch version is claimed.

Independent standard XML fixtures exercise assigned owner IDs, ordinary generated
parent/child IDs, assigned composite IDs, and native generated composite IDs.
SQL observations and real persistence events distinguish `prePersist` callbacks
from explicit flush attempts and completed ORM insertions. Ordinary `persist()`
produces no INSERT or flush event before explicit flush. `save()` retains its
immediate manager-wide flush, including unrelated pending work. Managed updates
remain deferred too. Wrong models fail before scheduling or SQL.

Missing native generated composite components explicitly reject `persist()` with
`LogicException` before scheduling or SQL. Complete supplied IDs use ordinary ORM
insertion, reload, and deferred managed updates. Missing remaining assigned key
parts retain Doctrine's existing validation. Native `save()` still inserts
immediately without attaching the original model, flushing unrelated work, or
committing the caller's transaction.

The import fixture reads seven source rows using three-row ordered key windows,
preloads only each window's owners, and creates seven destination records. It
performs **3 flushes**, **7 INSERTs**, and **7 SELECTs**: four source reads including
the empty final page, plus three owner preloads. Managed counts after successful
flushes are **9, 9, 3**, including source rows, owners, and destination records.
Each clear leaves **0** managed models, and each successful flush leaves no
scheduled insertions. Retained source/lookup references are released per chunk.
These are fixture counts, not production timings or a claim of multi-row INSERTs.

Caller transaction checks roll back multiple explicit flushes on the same
connection. Failed-flush checks cover standalone and nested caller transactions,
manager closure, explicit recovery on the retained connection, stale repository
ownership, and no automatic write replay. Existing lifecycle, native SQLite/MySQL
composite insertion, PHP migration dry-run, and rollback contracts pass in the
full suites. Regeneration refreshes repository bases and PHPDoc, preserves
concrete entity/query/repository files, and leaves a clean follow-up build check.

Only explicitly opted-in unique `commonorm_test_...` MySQL databases were created
and dropped. No consuming application source, configuration, or database was
changed. These package checks do not establish application integration or
production performance. Changes remain uncommitted.

## Typed related-record EXISTS predicates, issue #12 (2026-12-09)

Work started from clean revision `30d0612` in the existing checkout. The approved
implementation is on `codex/related-exists`. The non-MySQL baseline passed before
source changes.

| Check | Result |
| --- | --- |
| Baseline, host PHP **8.6.0**, non-MySQL suite | **410 tests, 9,078 assertions; passed** |
| Focused related-query contracts on PHP **8.5.13**, SQLite/MySQL, before final guard additions | **26 tests, 206 assertions; passed** |
| Final full non-MySQL suite, PHP **8.6.0**, SQLite **3.54.1** | **426 tests, 9,195 assertions; passed** |
| Final full Docker suite, PHP **8.5.13**, SQLite **3.46.1**, MySQL **8.4.13** | **670 tests, 21,585 assertions; no failures, 1 existing platform skip** |
| All **55 PHP snippets** in the updated guides, parsed as programs or class members | **Passed on PHP 8.6.0 and 8.5.13** |
| All **71 checked relative documentation links**, including heading targets | **Resolved** |
| `git diff --check` | **Passed** |

Installed query dependencies were Doctrine ORM **3.8.0**, DBAL **4.6.0**, and
PHPUnit **12.5.48**. PHP 8.5 compatibility was tested on **8.5.13**. The full
single-process suite initially exhausted the former **384M** test limit because
PHP retains each fixture's uniquely namespaced generated classes. Generated child
APIs enlarge those definitions. The package-test limit is now **512M**, with
observed peaks of **235 MB** on the host and **412 MB** in Docker. Application
memory settings are unchanged. The skip is the existing inherited
`MySqlChildLookupTest::testTextKeysOnSqlite`: MySQL cannot use the fixture's TEXT
primary/foreign keys without unsupported prefix definitions.

Independent fixtures establish that a recent Email and an old Sms cannot satisfy
an old-Email search on the same parent. Multiple matching children yield unique
parents, with an ordinary second page executing exactly **2 SELECTs**: count and
row selection. SQL and hydration observations establish no root collection join,
row-selection DISTINCT, identifier-window SELECT, or child entity loading. These
are fixture query counts, not production timings; MySQL execution plans determine
timing benefits.

The same behavioral expectations run on SQLite and opted-in MySQL. Coverage includes
NOT EXISTS and empty child sets, root-column OR searches, child-local OR groups,
enum ordinal/list and timestamp/list conversions, named-group replacement and
clearing, independent parent clones, retained child snapshots, alias/parameter
collisions, multiple associations, derived parent keys, composite child keys,
nested self-relations, and invalid or unfinished scopes. Timestamp boundary
fixtures respect the existing mapping's SQLite microseconds and MySQL whole
seconds. No temporal storage behavior changed.

Generated child types extend concrete application queries while keeping related
mode/end methods off ordinary queries. Regeneration preserves concrete files and
leaves a clean follow-up build check. Conflicting generated entry-point names and
unowned child destinations fail before writes. Only completed parents execute or
clone; invalid child shapes fail before SQL or parent parameter transfer.

Only unique opted-in `commonorm_test_...` databases and the package's disposable
Docker services were used. These checks do not establish consuming-application
integration, publication, or deployment. Changes remain uncommitted.

## Related EXISTS acceptance validation, issue #12 (2026-12-09)

Validation started from clean revision `2e64093` in the existing checkout. Both
unchanged baselines passed before the approved test/documentation changes on
`codex/validate-related-exists`. No runtime or generator change was needed.

| Check | Result |
| --- | --- |
| Unchanged non-MySQL baseline, PHP **8.6.0**, SQLite **3.54.1** | **426 tests, 9,195 assertions; passed** |
| Unchanged full Docker baseline, PHP **8.5.13**, SQLite **3.46.1**, MySQL **8.4.13** | **670 tests, 21,585 assertions; no failures, 1 existing platform skip** |
| Focused related-query and generation contracts, PHP **8.6.0**, SQLite | **19 tests, 177 assertions; passed** |
| Focused related-query and generation contracts, PHP **8.5.13**, SQLite/MySQL | **33 tests, 343 assertions; passed** |
| Final full non-MySQL suite, PHP **8.6.0**, SQLite **3.54.1** | **426 tests, 9,249 assertions; passed** |
| Final full Docker suite, PHP **8.5.13**, SQLite **3.46.1**, MySQL **8.4.13** | **670 tests, 21,693 assertions; no failures, 1 existing platform skip** |
| All **42 PHP snippets** in `QUERIES.md`, parsed as programs or class members | **Passed on PHP 8.6.0 and 8.5.13** |
| Changed test PHP syntax and `git diff --check` | **Passed** |

The installed dependencies were Doctrine ORM **3.8.0**, DBAL **4.6.0**, and PHPUnit
**12.5.48**. Full-suite observed memory remained **235 MB** on the host and
**412 MB** in Docker, within the existing **512M** package-test limit. The sole
skip was `MySqlChildLookupTest::testTextKeysOnSqlite`, whose TEXT primary/foreign
keys MySQL cannot support with the fixture's definitions. Every related-query
contract ran on both databases without a skip.

The focused commands were:

```sh
composer test -- --exclude-group mysql --filter 'RelatedQueryTest|GenerationContractTest'
docker compose run --build --rm php php vendor/bin/phpunit --filter 'RelatedQueryTest|GenerationContractTest' --display-skipped
```

The full checks used `composer test -- --exclude-group mysql` on the host and
`docker compose run --build --rm php` in Docker, adding `--display-skipped` to the
final container's PHPUnit command. Compose supplies the explicit MySQL opt-in and
test credentials. Only unique `commonorm_test_...` databases were created/dropped.

The existing result, SQL-count, and hydration tests passed again. Together with
the strengthened regression coverage, they establish:

1. EXISTS/NOT EXISTS, empty child sets, same-row restrictions, and nested scopes
   retain their documented meaning. Enum/date conversion and independent
   association, derived-parent, and composite-child fixtures pass on both engines.
2. Named OR replacement/clearing owns all child bindings. Sibling aliases,
   parameter collisions, completed parent clones, and retained child snapshots
   remain independent.
3. A supported nonempty second page uses exactly **2 SELECTs**, count plus root
   rows, without duplicate roots, child hydration, a root collection join,
   row-selection DISTINCT, or an identifier-window fetch.
4. Unfinished scopes and closed children reject reads, writes, and cloning before
   SQL. Mode selection remains explicit, including last-selection-wins behavior;
   the generated completion method declares `end(): void`.
5. Unsupported child limits, offsets, ordering, fetch/custom selections, DISTINCT,
   collection pagination, GROUP BY, HAVING, INDEX BY, and hints reject before SQL.
   The new binding checks retain the parent's existing predicate, parameter
   object, and value without importing the rejected child's binding.
6. A deliberately stale query base and child subtype are detected and restored.
   Concrete entity, query, and repository files retain application-owned edits,
   and the follow-up generation check is clean. Child types still inherit the
   concrete application's alias-aware methods.

The [query guide](QUERIES.md#related-record-exists-and-not-exists) now includes a
complete alias-aware custom-method example and makes the rejection boundaries
and inverse relationship direction explicit. These scopes do not provide a
general owning-side join traversal API.

The package acceptance checks pass on the exact runtimes above. PHP examples
were parsed without executing application code. These fixture query counts do
not establish production timings or execution plans; consuming-application
integration and rollout remain separate. Changes remain local and uncommitted.

## Bounded CSV export example (issue #15)

The [export example](examples/export-report-rows.php) is exercised by
`BoundedCsvExportTest` after substituting only its application namespace.
Independent XML models and rows are generated in a unique temporary project.
A file-backed SQLite database allows the real `Project::createManager()` path
to open a separate connection. The fixture's concrete factory adds DBAL SQL
logging and ORM hydration observations; it does not replace the query methods
or return mocked query results.

| Check | Result |
| --- | --- |
| Unchanged non-MySQL baseline, PHP **8.6.0**, SQLite **3.54.1** | **440 tests, 10,012 assertions; passed** |
| Final full non-MySQL suite, PHP **8.6.0**, SQLite **3.54.1** | **464 tests, 10,488 assertions; passed** |
| Final full non-MySQL suite in Docker, PHP **8.5.13**, SQLite **3.46.1** | **464 tests, 10,488 assertions; passed** |
| All **52 PHP snippets** in README and guides, plus the new factory template | **Parsed on PHP 8.6.0 and 8.5.13** |
| Changed PHP syntax and local Markdown file/heading links | **Passed** |

The full suites include **24 new export cases**. Installed dependencies were
Doctrine ORM **3.8.0**, DBAL **4.6.0**, and PHPUnit **12.5.48**. Observed full-suite
memory was **243 MB** on the host and **239 MB** in Docker, within the existing
test-only **512M** limit. Those figures describe the package test process, not
an application's export memory or a benchmark comparison.

The checks establish the following behavior:

1. Five authorized roots with ID gaps and a zero key export exactly once in
   ascending order across two full chunks and one partial chunk. Interleaved
   roots from another tenant remain excluded from every chunk. CSV content is
   independently checked, including commas, quotes, backslashes, and newlines.
2. The fixture uses three bounded root SELECTs and three bounded owner SELECTs,
   with no pagination COUNT or growing OFFSET. Two rows reach output before the
   second root read. An exact batch multiple adds one final empty root SELECT;
   an empty batch issues no owner SELECT.
3. Weak references show that previous root models and owner lookups are gone
   before the next root read. The dedicated identity map is empty at each
   boundary and contains at most four managed objects in the two-root fixture.
   No absolute memory or timing threshold is asserted.
4. Empty input, explicit row caps, normal file replacement, missing owners,
   initialization/query failures, zero-byte and positive incomplete output
   writes, and final flush failure use the documented cleanup/error paths.
5. The caller's static scope, separate manager/connection, active transaction,
   pending edit, and pending insert survive the relevant export paths. Pending
   writes remain flushable by their caller after success, early termination,
   and later output failure. The export issues no data writes itself.

The full-suite commands were:

```sh
composer test -- --exclude-group mysql
docker compose run --build --rm --no-deps php php vendor/bin/phpunit --exclude-group mysql
docker compose down
```

The Docker invocation uses the checkout's installed dependencies and starts
only PHP. MySQL tests were excluded; no MySQL or application database was opened
for this change. Existing runtime, generated-query, and persistence code was
unchanged. The [guide](QUERIES.md#bounded-csv-exports) records unsupported
key/sort/fetch shapes, authorization of related data, concurrent changes,
snapshot choices, child-size and buffering limits, partial-output handling, and
the measurements required for consuming-application adoption. No consuming
application was edited, converted, benchmarked, or deployed.

## Runtime mapping cache checks

On December 10, 2026, the unchanged baseline passed on PHP 8.6.0:
`composer test -- --exclude-group mysql` reported **604 tests / 11,132 assertions**.
After the runtime-summary change, the same command passed **619 tests / 11,305
assertions**. The focused cache regression suite passed **15 tests / 164 assertions**
in fresh child processes.

The final full Docker run used **PHP 8.5.13**, Doctrine ORM **3.8.0**, DBAL **4.6.0**,
and Symfony Cache **8.2.0** against the compose-managed **MySQL 8.4** service. It
passed **1,016 tests / 25,222 assertions**, with one expected skip:
`MySqlChildLookupTest::testTextKeysOnSqlite`, because MySQL does not support that
SQLite TEXT-primary-key scenario. Tests used only uniquely named disposable package
databases. No application database/configuration was selected or changed.

The [runtime cache report](RUNTIME-CACHE.md) documents cold/warm separate-process
benchmarks, explicit OPcache settings, proof that XML readers are bypassed when warm,
and Track's upgrade/deployment steps. These checks establish package behavior, not
production integration, endpoint performance, publication, or deployment.
