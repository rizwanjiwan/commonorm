# Working on commonorm

1. Preserve the user's plan-approval, coding, Git identity/signing, and commit/push requirements. An already approved change does not need repeated approval.
2. This is a reusable package. Keep its source, tests, and documentation independent of consuming applications. Change application repositories only when the user separately requests that scope.
3. Target PHP 8.5+. Use standard Doctrine XML and its installed XSD. Keep unsupported generation/import features explicit; do not silently discard schema behavior.
4. Keep generated entity/query/repository bases separate from concrete application classes. Rebuild bases; preserve concrete files. Do not add a custom runtime XML driver, ORM switch, dual-write adapter, magic column access, or second repository registry.
5. Generate explicit named methods, column/enum constants, typed properties, and complete PHPDoc. Declare properties before constructors. Avoid property promotion, anonymous functions, pass-by-reference, callback array transformations, sprintf, and loop break/continue.
6. Use typed records across internal boundaries. Arrays remain appropriate for lists/maps and Doctrine/Symfony/serialization payloads.
7. Use Doctrine's existing services before adding infrastructure. CLI registration must remain lazy so list/help/init/build work before generated classes or a database exist.
8. Use the configured PSR logger through an instance `$log` property where logging is needed. Avoid logging credentials or row contents.
9. Preserve original enum ordinals, defaults, physical types, identifier order, index/constraint definitions, and relationship targets. Check both MySQL and SQLite behavior when these change.
10. Keep PHP data migrations on the runner's own connection. Their dry-run tests must establish that PHP writes are skipped. Never retry failed writes automatically.
11. Use commonpub for shared application configuration, logging, and temporary paths. Keep `Configuration` as the typed boundary and preserve explicit injection. Default XML mappings live in `schema/`; `config` is the shared file. Respect commonpub's first initialization and file/environment precedence.

## Validation

Run the existing baseline before changes, then focused and full relevant tests:

```sh
composer test -- --exclude-group mysql
```

The reproducible PHP 8.5/MySQL environment is:

```sh
docker compose run --build --rm php
docker compose down
```

MySQL tests require explicit opt-in and test credentials. They create/drop only unique `commonorm_test_...` databases. Never select or migrate an application database as a package test fixture. Do not change a reference application's runtime or source configuration to make tests pass.

Update generated templates, related PHPDoc, tests, and user documentation together when public behavior changes. Report exact runtime versions and limits. Do not claim application integration, browser review, publication, or deployment from package tests alone.
