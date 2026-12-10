# Runtime mapping cache

Production manager initialization reuses a validated summary across ordinary PHP-FPM
requests. It no longer constructs every mapping model before consulting Doctrine's
metadata cache. Public project, factory, configuration, and generated APIs stay the same.

## What is cached

1. A SHA-256 fingerprint of the project identity, validation dependencies, and mapping catalog/content.
2. DBAL enum type names and their labels in the original ordinal order.
3. Physical table names used by `OwnedTables`. Its migration-bookkeeping exception remains unchanged.

`EntityManagerFactory` owns the small loading path. `RuntimeMappingInformation` is an
immutable typed record at the cache serialization boundary. There is no reusable cache
service, second metadata driver, new dependency, or cached manager/connection/entity state.

Symfony's existing `FilesystemAdapter` stores scalar summary payloads under
`Config::getTmpDir()/commonorm-cache/commonorm_runtime`. Doctrine continues using
`PhpFilesAdapter` under the same parent directory with a content-specific namespace.
Both caches must remain available across requests on a worker host. Hosts can populate
their own local caches; they do not need to share one cache over the network.

## Cache lookup and invalidation

Every initialization discovers and sorts the current `*.dcm.xml` filenames and hashes
all mapping bytes. This still performs directory and file I/O. A warm lookup does not
parse XML, validate it against the XSD, construct mapping models/fields/associations,
or traverse those models. Fingerprinting also includes:

1. Project root, configured mapping directory, and PHP namespace.
2. Installed CommonORM, Doctrine ORM, and DBAL versions/references from Composer.
3. The contents of Doctrine's installed XSD.
4. An explicit runtime-cache format/validation version in `EntityManagerFactory`.

Changing file contents, filenames, the file catalog, or any identity input selects a
new summary and Doctrine metadata namespace immediately. Preserved mtimes, same-size
edits, additions, deletions, and renames do not bypass invalidation. An empty catalog
still fails. Identical reverted content can reuse its previously validated cache.
When changing local summary extraction/validation rules without a new Composer
reference, maintainers must increment `RUNTIME_CACHE_VERSION` or clear the runtime cache.

On a miss, the existing `MappingReader` performs full XML/XSD and supported-feature
validation. Enum registrations are validated before the summary is saved. A second
fingerprint check rejects mappings changed during loading. Errors are not cached.
Useful XML filenames, XSD messages, and existing semantic errors remain visible.

Enum registration still runs on every manager creation, including warm requests.
DBAL's existing conflicting-type checks remain authoritative. Owned-table filtering
uses the cached catalog. Doctrine's standard XML driver and its XSD validation remain
enabled for metadata misses. Warming the runtime summary alone does not populate every
Doctrine metadata entry; unused entities may still need their first metadata load later.

`ENV=dev` and `ENV=test` bypass the persistent summary and read/validate mappings on
every initialization. Doctrine metadata remains in `ArrayAdapter` in those modes.
Generation and schema preparation retain their direct `MappingReader` calls. CLI
list/help/init remain lazy and need neither mappings nor an ORM connection.

## Concurrency and failures

Symfony writes a temporary file and atomically renames it into place on the supported
Mac/Linux deployment platforms. Concurrent cold requests may duplicate validation,
but each publishes complete data for the same immutable content key. No lock service
or new failure-retry mechanism is needed. Interrupted temporary files are not cache entries.

Malformed, incomplete, or structurally incompatible entries are treated as misses and
rebuilt. Symfony logs decoding/storage failures through the configured PSR logger;
the factory logs summary hits/rebuilds at debug and invalid payloads/failed writes at
warning. Cache write failure leaves the fully validated request usable and makes later
requests validate again. There is no retry of a database write.

Deploy mappings and generated PHP as a complete release rather than editing live
files individually. The before/after check detects changes during a cold read; it
cannot provide an atomic snapshot of an application being edited concurrently. Existing
requests and retained managers keep their normal request/job lifecycle.

## Track upgrade

1. Once this change is reviewed and separately published, replace Track's Composer pin
   `7e838650f8efc9f8dbc930160d79db51a1e4dced` with that published revision and update its
   lock file. There is no published revision for this uncommitted change yet.
2. Deploy vendor files, mappings, and matching generated classes together. No CommonORM
   API call, application configuration option, database migration, or generated-template
   change is required by this cache fix.
3. Keep the existing production environment selection and ensure PHP-FPM can read/write
   the resolved commonpub temporary directory across requests. A request-private or
   automatically emptied temporary directory prevents reuse.
4. The first request validates and builds the summary. Optionally initialize the project
   and load its metadata in the deployed release to warm both caches, using production
   configuration, the worker's filesystem identity, and the same resolved temporary root.
5. Mapping changes invalidate automatically; no per-deployment purge is required. Old
   content-keyed summary and metadata files are not automatically collected. Remove old
   cache directories during controlled maintenance when appropriate; the next request
   rebuilds them. Never clear a shared parent containing another application's temp data.
6. Apply the normal PHP deployment/OPcache worker restart procedure for changed PHP code,
   particularly when timestamp checking is disabled. No special XML timestamp setting
   is needed. Validate actual arrival, cookie-pixel, and tag endpoints after deployment;
   the package benchmark does not establish production endpoint performance.

## Regression checks and benchmark

`RuntimeMappingCacheTest` starts fresh PHP processes sharing only fixture files and a
cache directory. It covers cross-request reuse, enum ordinals and conflicts, owned
and unrelated tables, content edits with preserved timestamps, additions/deletions/
renames, invalid XML/XSD/semantic mappings, root/directory/namespace isolation, corrupt
entries, unavailable summary storage, development/test bypass, and concurrent creation.
A warm process must leave CommonORM's `MappingReader` and `Mapping\Xml` unloaded.
After explicit metadata requests, Doctrine's `FileDriver::classCache` must remain null,
proving its XML loading path was also avoided. This is a test-only observation of the
unmodified upstream driver, not a production driver replacement.

The reusable benchmark copies supplied mappings to a disposable project, generates
independent classes, and uses SQLite `:memory:`. It never loads application config,
connects to its database, or changes application files. For example:

```sh
# Export the factory used by Track for a like-for-like baseline.
git show 7e838650f8efc9f8dbc930160d79db51a1e4dced:src/Runtime/EntityManagerFactory.php > /tmp/commonorm-baseline-factory.php
php tests/Fixtures/runtime-cache/benchmark.php /path/to/track/schema 'canlytics\track\database' 20 /tmp/commonorm-baseline-factory.php 0
```

Each sample starts a separate PHP process. Baseline/warm cases share a cache directory
and have one unmeasured priming process. Each cold sample uses a new empty cache directory.
CPU is user plus system time from `getrusage()`; elapsed time uses `hrtime()` around
project construction and `getDefaultManager()`. Explicit metadata reads happen afterward
to populate/check Doctrine's cache. PHP startup, autoload bootstrap, configuration loading,
metadata-read time, database traffic, and full endpoints are outside the timed interval.
The operating-system filesystem cache is not flushed.

### Measurements on December 10, 2026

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
