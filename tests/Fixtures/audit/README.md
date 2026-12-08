# Generated composite identifier fixtures

`AuditRecord.dcm.xml.tpl` is standard Doctrine XML with one generated integer component and a second required identifier. Tests replace only its namespace and run `build`; model, query, and repository PHP always comes from the package tools.

`legacy.sqlite.sql` is independently specified SQLite DDL with a native integer primary key. It deliberately omits the full-pair unique index. Repository insertion must work before schema synchronization. The missing index must appear in a generated migration, and follow-up diffs must be empty after applying it. A focused variant omits the `AUTOINCREMENT` keyword to establish that `INTEGER PRIMARY KEY` already supplies generation; its existing reuse policy remains unchanged.

`composite.sqlite.sql` independently describes the former package SQLite layout, which required assigned IDs. Upgrade tests preserve supplied IDs, generate the physical key conversion through `migrations:diff`, and apply it through `migrations:migrate`. A fixture containing the same ID on distinct files must reject conversion transactionally and retain the original rows without renumbering.

The schema command and generated-migration paths test native ID assignment, full ORM identifiers, reads, updates, removal, rollback, explicit identifiers, non-reuse of committed IDs after deletion, and a native foreign key to the complete `(id, file_id)` pair. That foreign key must reject an existing ID paired with the wrong file. These SQL constraints are exercised directly because composite ORM association generation remains unsupported.

MySQL tests generate this same audit mapping, add its table through the schema command, and verify the original composite primary key, automatic IDs, complete-pair constraints, caller rollback, and explicitly assigned duplicate IDs on different files. They run in uniquely owned test databases against both the package and independent legacy schema setups.
