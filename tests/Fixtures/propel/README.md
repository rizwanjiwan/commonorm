# Independent schema fixtures

`reference.schema.xml` retains a representative Propel 2 schema: 60 tables, 548 columns, 72 ordinal enums, 51 foreign keys, 123 explicit indexes, and 3 unique constraints. Its namespace is generic. Tests use generated classes and uniquely owned databases.

`reference.mysql.statements.json` contains the SQL statements produced independently by Propel **2.0.1** through its MySQL platform from that XML. It includes Propel's implicit timestamp defaults, foreign-key constraint names, and supporting index names. It was retained before implementing the importer corrections. Commonorm did not produce these expected statements. Propel is not a package runtime or development dependency.

Keep this SQL as an independent expectation. Regenerating it through commonorm would remove its ability to catch differences between the two schema builders. If the source XML changes deliberately, regenerate the SQL using Propel's MySQL platform and review both changes together.

`LegacySchemaMySqlTest` executes these statements only inside its newly allocated `commonorm_test_...` database. The retained setup script temporarily disables foreign-key checks to create tables whose referenced tables appear later. It restores checks before any behavior test and asserts that they are enabled. Test writes and removals keep constraints enabled.

The test then imports the XML through commonorm, requires an empty schema diff, records a baseline without replaying schema SQL, and runs the same generated-model contracts used against a commonorm-created schema. This checks compatibility with an independently created database rather than only comparing commonorm with itself.
