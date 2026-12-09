# Independent schema fixtures

`reference.schema.xml` retains a representative Propel 2 schema: 60 tables, 548 columns, 72 ordinal enums, 51 foreign keys, 123 explicit indexes, and 3 unique constraints. Its namespace is generic. Tests use generated classes and uniquely owned databases.

`reference.mysql.statements.json` contains the SQL statements produced independently by Propel **2.0.1** through its MySQL platform from that XML. It includes Propel's implicit timestamp defaults, foreign-key constraint names, and supporting index names. It was retained before implementing the importer corrections. Commonorm did not produce these expected statements. Propel is not a package runtime or development dependency.

Keep this SQL as an independent expectation. Regenerating it through commonorm would remove its ability to catch differences between the two schema builders. If the source XML changes deliberately, regenerate the SQL using Propel's MySQL platform and review both changes together.

`LegacySchemaMySqlTest` executes these statements only inside its newly allocated `commonorm_test_...` database. The retained setup script temporarily disables foreign-key checks to create tables whose referenced tables appear later. It restores checks before any behavior test and asserts that they are enabled. Test writes and removals keep constraints enabled.

The test then imports the XML through commonorm, requires an empty schema diff, records a baseline without replaying schema SQL, and runs the same generated-model contracts used against a commonorm-created schema. This checks compatibility with an independently created database rather than only comparing commonorm with itself.

`compatibility.schema.xml` adds a small generic schema covering database-level vendor inheritance, a per-table collation override, table-level FULLTEXT hints, one explicit multi-column FULLTEXT index, ordinary/composite/unique indexes, display-width integer declarations, signed/unsigned FLOAT, lowercase logical types, and an `isCrossRef` junction with additional fields.

`compatibility.mysql.statements.json` was rendered independently by the installed upstream Propel **2.0.1** MySQL platform and `QuickBuilder`, without loading an application bootstrap or connecting to its database. The expected DDL retains integer display-width spellings and proves the actual FLOAT declarations, per-index FULLTEXT flags, inherited table options, and junction keys. Commonorm does not generate this expected SQL.

The native MySQL tests run these definitions through both the retained SQL and commonorm's schema command inside owned test databases, then require empty schema differences. They verify real FULLTEXT search, physical numeric types/unsignedness, defaults, and junction persistence, uniqueness, foreign keys, and removal. SQLite tests check generated metadata, ordinary-index substitution notices, typed round trips, and empty follow-up differences. Invalid settings and misspelled attributes must still fail before partial mappings are written.

`numeric-overrides.schema.xml` isolates physical INT/BIGINT overrides in both directions, an owning foreign key with different logical type spellings, signed values, generated identifiers, and lowercase/mixed-case enums. Its enums cover all three ordinals, both default attributes, zero/nonzero defaults, nullable columns without defaults, and nullable columns with defaults.

`numeric-overrides.mysql.statements.json` was rendered independently by upstream Propel **2.0.1** `QuickBuilder`, `MysqlPlatform`, and `SqlParser`. It uses no commonorm schema builder or consuming-application bootstrap/database. Native tests run this SQL and commonorm-created tables, require empty diffs, inspect actual widths/signedness, and exercise unsigned values through generated methods. SQLite tests use the same XML for generated methods, relations, enum storage/defaults/nullability, and freshness. Keep this expected SQL independent when extending the fixture.
