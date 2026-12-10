# Runtime mapping cache

`commonorm build` generates `commonorm-mappings.json` beside the generated PHP under
`COMMONORM_SOURCE_DIR` (normally `src/Database`). Track it in Git and deploy it with
the matching XML, generated classes, and locked Composer dependencies. Production
loads this portable summary without discovering or hashing XML files on every request.

## Generated release artifact

The deterministic JSON contains:

1. A generated-file ownership marker and explicit format/validation version.
2. The PHP namespace and relative mapping/source directory settings.
3. Installed CommonORM, Doctrine ORM, and DBAL versions and references.
4. A fingerprint of those identities, sorted relative XML filenames and their contents,
   and Doctrine's installed XSD contents.
5. Validated enum definitions in original storage order and physical owned-table names.

There are no timestamps, absolute host paths, credentials, connection settings, entity
instances, or database schema/version records. Identical releases generate identical
bytes when moved between hosts or built with `ENV=dev`, `test`, or `prod`.
`MappingManifest` owns the artifact boundary and returns the existing immutable
`RuntimeMappingInformation`. Doctrine still owns metadata and the standard XML driver.
No additional dependency, custom driver, or runtime configuration switch is required.

Build validates the XML and generated PHP before publishing any files. The existing
atomic writer protects application-owned destinations, preserves concrete PHP, and
writes the manifest last. Unchanged artifacts are not rewritten. A before/after input
fingerprint rejects mappings changed during generation. Publish a complete release;
individual atomic writes do not make a live in-place application deployment atomic.

## Build and deployment

1. Install the release's locked dependencies and run `vendor/bin/commonorm build`.
   Build needs neither generated classes nor an ORM database connection. Commit the
   manifest with the generated bases and deploy both alongside the matching XML.
2. Run `vendor/bin/commonorm build --check` against the final release before serving
   traffic. It hashes and validates the current mappings and XSD and compares every
   generated artifact, including JSON, without writing. Missing or stale output fails.
3. Migration commands and schema create/update/validate commands check a present
   manifest's identity and fingerprint before proceeding. Stale or invalid artifacts
   fail with an instruction to run `commonorm build`; commands do not repair them.
   Applying a database migration does not alter XML and does not regenerate artifacts.
4. Use production environment settings and keep commonpub's resolved `TMP_DIR`
   writable and stable across requests. Doctrine metadata stays in its normal local
   `PhpFilesAdapter` under `TMP_DIR/commonorm-cache`; do not commit those cache files.
5. Optionally run `vendor/bin/commonorm orm:info` on each deployed host with production
   configuration and the worker's filesystem identity to populate Doctrine metadata.
   This command loads all metadata using the standard XML driver and does not alter
   application tables. Manager initialization can require a working configured database.
6. Apply the application's normal PHP/OPcache worker restart procedure for changed
   generated PHP. Old managers retain their existing identity maps until their normal
   request/job boundary. Validate application behavior separately from package tests.

Production trusts the release artifact for XML freshness. It checks the format and
Composer/configuration identities, but deliberately does not reread XML or XSD bytes.
An XML edit without rebuilding can therefore leave a production summary or metadata
stale. A compatible old artifact is not proof that the files still match: deployment
must run the check above. Never edit mappings in place while a release serves traffic.
When changing extraction/validation rules without a new package reference, bump
`MappingManifest::FORMAT_VERSION` as well as the legacy runtime cache version where
those rules also affect its summary.

The generated file is read-only during requests. Separate hosts can use the same
tracked artifact while keeping independent runtime metadata caches. Absolute project
roots remain part of metadata cache namespaces, so relocated projects do not reuse
another deployment's local metadata. Rebuilding changed XML selects a new namespace;
no cache purge is needed. Old namespaces are not automatically collected. Remove only
an application's own obsolete caches during controlled maintenance.

## Development, older projects, and failures

`ENV=dev` and `ENV=test` ignore the artifact and retain direct XML/XSD validation and
in-memory metadata caching. They still generate the same portable artifact at build.
Generation and schema preparation continue to use the existing `MappingReader`.
CLI list/help/init remain lazy and need neither mappings nor an ORM connection.

Projects without the artifact retain the previous content-hashed production summary
cache. Each factory creation discovers/sorts mappings and hashes XML/XSD contents,
including root/namespace/directory and installed package identities. Cache hits skip
CommonORM parsing and validation. Preserved mtimes, same-size edits, catalog changes,
and invalid XML retain their previous invalidation/error behavior on this path.
Symfony stores these summaries under `TMP_DIR/commonorm-cache/commonorm_runtime`.

Malformed, unreadable, or incompatible generated artifacts log a warning and fall
back to that validated runtime path. Missing artifacts silently retain compatibility.
Explicit migration/schema checks reject a present invalid artifact instead of using
it. If corruption removed the ownership marker, remove the damaged generated JSON
and rebuild; build will not overwrite an unmarked application-owned destination.

Useful debug messages are:

1. `Loaded the generated commonorm mapping manifest.` for the production fast path.
2. `Reused the commonorm runtime mapping summary.` for a legacy content-cache hit.
3. `Validated the commonorm runtime mapping summary.` for direct validation/rebuild.

Enum registration still checks DBAL's process-global conflict boundary on every
creation. Owned-table filtering retains its migration-bookkeeping exception. Doctrine
metadata misses still parse XML with its installed XSD. Neither path retries database
writes or retains managers, connections, or entities in a persistent cache.

## Verification and benchmark

`MappingManifestTest` covers deterministic and nonmutating builds, missing/unowned
artifacts, root relocation, enum ordinals/table ownership, cold/warm Doctrine metadata,
startup without a mapping directory, stale inputs, malformed/incompatible JSON,
dev/test bypass, and rejection before database access by migration/schema commands.
`RuntimeMappingCacheTest` retains cross-process coverage of legacy content caching,
including catalog edits, corrupt entries, unavailable storage, and concurrency.

Validation on December 10, 2026 passed the non-MySQL suite on native PHP 8.6.0
(644 tests, 11,415 assertions) and the complete Docker suite on PHP 8.5.13 with
MySQL 8.4.13 (1,041 tests, 25,336 assertions, one skipped test). These package tests
do not establish consuming-application integration or production deployment.

The benchmark copies supplied mappings into a disposable project, generates separate
classes, and uses SQLite `:memory:`. It never reads application configuration or opens
an application database:

```sh
php tests/Fixtures/runtime-cache/benchmark.php /path/to/schema 'App\Database' 20
```

`content_warm` measures the fallback without a manifest and with warm runtime caches.
`cold` uses a manifest with a fresh Doctrine cache; `warm` uses the manifest and warm
Doctrine metadata. Each sample is a fresh PHP process; warm modes have one unmeasured
priming sample. Optional fourth/fifth arguments select a baseline factory file and
CLI OPcache setting. Results include CPU, elapsed time, and XML-reader observations.

Timings cover project construction and `getDefaultManager()`. PHP startup, autoload
bootstrap, application configuration, and explicit metadata loads after that interval
are excluded. The OS filesystem cache is not flushed. Standalone CLI processes do
not model persistent PHP-FPM OPcache or complete application endpoints.

### Generated-manifest measurements on December 10, 2026

These runs used 60 mappings imported from the package's independent
`tests/Fixtures/propel/reference.schema.xml` into a disposable input project. Each
row is the mean of 30 fresh PHP processes. CLI OPcache and JIT were disabled;
`opcache.file_cache` was empty, `validate_timestamps=1`, and `revalidate_freq=2`.
The runtime dependencies were Doctrine ORM 3.8.0, DBAL 4.6.0, and Symfony Cache 8.2.0.

| Runtime / environment | Factory/cache state | CPU ms | Elapsed ms |
| --- | --- | ---: | ---: |
| PHP 8.6.0, native macOS / Mac Studio | Content-hashed cache, warm | 10.64 | 10.85 |
| PHP 8.6.0, same environment | Manifest, cold Doctrine cache | 9.00 | 9.02 |
| PHP 8.6.0, same environment | Manifest, warm Doctrine cache | 8.81 | 8.82 |
| PHP 8.5.13, Linux ARM64 / Docker Desktop on Mac Studio | Content-hashed cache, warm | 10.75 | 16.64 |
| PHP 8.5.13, same environment | Manifest, cold Doctrine cache | 9.85 | 15.51 |
| PHP 8.5.13, same environment | Manifest, warm Doctrine cache | 9.33 | 15.14 |

CommonORM's XML reader stayed unloaded in every manifest sample. Explicit metadata
requests after the timed interval loaded Doctrine XML in all 30 cold samples and
none of the warm samples. Cold metadata parsing is therefore not included in the
cold row's startup time. Warm initialization CPU fell about 17% natively and 13%
in Docker in this sample. Filesystem behavior and concurrent host load affect wall
time; these fixture results do not establish application or production performance.

## Historical measurements before generated manifests

These December 10, 2026 results describe the earlier content-hashed runtime cache,
not the generated-manifest implementation. The “new factory” rows below refer to that
earlier implementation; its cold requests still parsed XML during timed initialization.

Temporary copies of Track's **91 mapping files** were used. The baseline factory was
exported from its pinned revision `7e838650f8efc9f8dbc930160d79db51a1e4dced`;
other package code/dependencies were shared with the candidate to isolate the factory change.
Each row reports means from **20 independent PHP processes**:

| Runtime | CLI OPcache | Factory/cache state | CPU ms | Elapsed ms |
| --- | --- | --- | ---: | ---: |
| PHP 8.5.13, Linux ARM64 / Docker Desktop on Mac Studio | Off | Pinned factory, warm Doctrine cache | 69.78 | 80.90 |
| PHP 8.5.13, same environment | Off | New factory, cold caches | 77.74 | 90.70 |
| PHP 8.5.13, same environment | Off | New factory, warm caches | 11.59 | 17.73 |
| PHP 8.5.13, same environment | On | Pinned factory, warm Doctrine cache | 79.71 | 90.69 |
| PHP 8.5.13, same environment | On | New factory, cold caches | 79.99 | 91.02 |
| PHP 8.5.13, same environment | On | New factory, warm caches | 20.83 | 26.99 |
| PHP 8.6.0, native macOS / Mac Studio | Off | Pinned factory, warm Doctrine cache | 72.53 | 73.01 |
| PHP 8.6.0, same environment | Off | New factory, cold caches | 76.39 | 77.03 |
| PHP 8.6.0, same environment | Off | New factory, warm caches | 11.44 | 11.46 |
| PHP 8.6.0, same environment | On | Pinned factory, warm Doctrine cache | 86.22 | 86.44 |
| PHP 8.6.0, same environment | On | New factory, cold caches | 94.84 | 95.27 |
| PHP 8.6.0, same environment | On | New factory, warm caches | 23.56 | 23.58 |

JIT was disabled. OPcache file caching was unset. In the PHP 8.5 runs,
`opcache.validate_timestamps=1` and `opcache.revalidate_freq=2`; the probe confirmed
OPcache inactive/active for the respective modes. Standalone CLI processes do not
retain the same shared OPcache between invocations, so enabling it here also measures
bytecode compilation on each new process. These are not PHP-FPM OPcache measurements.
The disabled-OPcache result directly demonstrates cross-process filesystem-cache reuse.

Across every warm candidate sample, CommonORM's `MappingReader` and `Mapping\Xml`
remained unloaded, and Doctrine's parsed-file cache remained null after metadata
requests. Baseline samples loaded CommonORM's XML reader in 20/20 processes even
with warm Doctrine metadata. Every candidate cold sample loaded/validated mappings.

The PHP 8.5 disabled-OPcache warm case used about **83% less initialization CPU** than
the pinned factory. Cold initialization pays for validation, the extra fingerprint
check, and summary publication. These measurements use a disposable SQLite manager,
not Track's MySQL connection, production workload, or complete endpoints. They do not
supersede Track's earlier PHP 8.5 mapping-read-only measurement of 58.3 ms CPU; this
benchmark times a broader initialization interval on different runtimes/environments.
