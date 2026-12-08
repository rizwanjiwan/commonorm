<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\EntityInterface;
use rizwanjiwan\commonorm\Mapping\Xml;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use Symfony\Component\Console\Tester\CommandTester;

/** Exercise generated composite-identifier repositories against independent and tool-created SQLite tables. */
class SqliteCompositeIdentifierTest extends PackageTestCase
{
    /** Build the generic audit model using the public CLI before metadata or PHP model classes load.
     * @return void
     * @throws \Exception If initialization, fixture writing, or generation fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->command('init', ['--namespace' => $this->configuration->namespace]);
        $template = file_get_contents(__DIR__.'/Fixtures/audit/AuditRecord.dcm.xml.tpl');
        $path = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->configuration->namespace).'.entities.AuditRecord.dcm.xml';
        file_put_contents($path, str_replace('NAMESPACE', $this->configuration->namespace, $template));
        $this->command('build');
    }

    /** Independent legacy DDL and both supported schema-creation tools must share the same save API.
     * @return iterable<string, array{string}> Schema setup routes.
     */
    public static function schemaModes(): iterable
    {
        yield 'independent legacy table' => ['legacy'];
        yield 'schema creation command' => ['schema'];
        yield 'generated native migration' => ['migration'];
    }

    /** Repeated saves populate distinct IDs, preserve full-identifier reads, and support managed removal.
     * @param string $mode Independent DDL or public tool used to create this database.
     * @return void
     * @throws \Exception If schema creation, persistence, hydration, or removal fails.
     */
    #[DataProvider('schemaModes')]
    public function testGeneratedIdsAndCompleteIdentifierRoundTrips(string $mode): void
    {
        $this->createAuditSchema($mode);
        $class = $this->generated('entities\\AuditRecord');
        $repository = $class::getRepository();
        $first = $this->newAudit(41, 'first');
        $second = $this->newAudit(41, 'second');
        $third = $this->newAudit(42, 'third');
        foreach ([$first, $second, $third] as $model) {
            self::assertNull($model->getId());
            $repository->save($model);
            self::assertGreaterThan(0, $model->getId());
        }
        self::assertGreaterThan($first->getId(), $second->getId());
        self::assertGreaterThan($second->getId(), $third->getId());
        $manager = $this->project->getDefaultManager();
        self::assertSame(['id', 'fileId'], $manager->getClassMetadata($class)->getIdentifierFieldNames());
        self::assertFalse($manager->contains($first), 'The initial DBAL insert does not attach a model to ORM.');
        $manager->clear();
        $loaded = $repository->query()->filterById($second->getId())->filterByFileId(41)->requireOne();
        self::assertSame('second', $loaded->getDetails());
        self::assertSame('123456', $loaded->getCreated()->format('u'));
        self::assertNull($repository->query()->filterById($second->getId())->filterByFileId(42)->findOne());
        $loaded->setDetails('updated');
        $repository->save($loaded);
        $manager->clear();
        $loaded = $repository->query()->filterById($second->getId())->filterByFileId(41)->requireOne();
        self::assertSame('updated', $loaded->getDetails());
        $repository->remove($loaded);
        self::assertNull($repository->query()->filterById($second->getId())->filterByFileId(41)->findOne());
        self::assertSame(2, $repository->query()->count());
        $this->command('build', ['--check' => true]);
    }

    /** Repository insertion participates in the caller's existing transaction without committing it.
     * @param string $mode Independent DDL or public tool used to create this database.
     * @return void
     * @throws \Exception If transaction handling or repository execution fails.
     */
    #[DataProvider('schemaModes')]
    public function testGeneratedInsertRollsBackOnTheExistingConnection(string $mode): void
    {
        $this->createAuditSchema($mode);
        $manager = $this->project->getDefaultManager();
        $connection = $manager->getConnection();
        $class = $this->generated('entities\\AuditRecord');
        $model = $this->newAudit(51, 'rolled back');
        $connection->beginTransaction();
        try {
            $class::getRepository($manager)->save($model);
            self::assertGreaterThan(0, $model->getId());
            self::assertSame($connection, $manager->getConnection());
            self::assertTrue($connection->isTransactionActive());
            self::assertSame(1, $connection->getTransactionNestingLevel());
            self::assertSame(1, $class::getRepository($manager)->query()->filterById($model->getId())->filterByFileId(51)->count());
        } finally {
            $connection->rollBack();
        }
        $manager->clear();
        self::assertSame(0, $class::getRepository($manager)->query()->count());
        // A database rollback cannot undo the ID already assigned to a PHP object. Discard that object.
        self::assertGreaterThan(0, $model->getId());
        self::assertFalse($connection->isTransactionActive());
    }

    /** AUTOINCREMENT prevents reuse of the highest committed ID after that row has been removed.
     * @param string $mode Independent DDL or public tool used to create this database.
     * @return void
     * @throws \Exception If persistence or removal fails.
     */
    #[DataProvider('schemaModes')]
    public function testCommittedIdsAreNotReusedAfterDeletion(string $mode): void
    {
        $this->createAuditSchema($mode);
        $class = $this->generated('entities\\AuditRecord');
        $repository = $class::getRepository();
        $model = $this->newAudit(61, 'committed');
        $repository->save($model);
        $id = $model->getId();
        $repository->remove($repository->query()->filterById($id)->filterByFileId(61)->requireOne());
        $replacement = $this->newAudit(61, 'after deletion');
        $repository->save($replacement);
        self::assertGreaterThan($id, $replacement->getId());
    }

    /** A native composite foreign key checks both values even when the supplied audit ID exists.
     * @param string $mode Public tool used to create the table with its full-identifier unique index.
     * @return void
     * @throws \Exception If schema setup or constraint verification fails.
     */
    #[DataProvider('toolModes')]
    public function testForeignKeyRequiresTheCompleteMatchingPair(string $mode): void
    {
        $this->createAuditSchema($mode);
        $class = $this->generated('entities\\AuditRecord');
        $model = $this->newAudit(71, 'referenced');
        $class::getRepository()->save($model);
        $connection = $this->project->getDefaultManager()->getConnection();
        $connection->executeStatement('CREATE TABLE audit_references (audit_id INTEGER NOT NULL, audit_file_id INTEGER NOT NULL, FOREIGN KEY (audit_id, audit_file_id) REFERENCES audit_records (id, file_id))');
        self::assertSame(1, $connection->fetchOne('PRAGMA foreign_keys'));
        $connection->executeStatement('INSERT INTO audit_references (audit_id, audit_file_id) VALUES (?, ?)', [$model->getId(), 71]);
        try {
            $connection->executeStatement('INSERT INTO audit_references (audit_id, audit_file_id) VALUES (?, ?)', [$model->getId(), 72]);
            self::fail('An existing ID paired with the wrong file must be rejected.');
        } catch (ForeignKeyConstraintViolationException) {
            self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM audit_references'));
        }
        try {
            $connection->executeStatement('DELETE FROM audit_records WHERE id = ? AND file_id = ?', [$model->getId(), 71]);
            self::fail('A referenced complete identifier must prevent parent removal.');
        } catch (ForeignKeyConstraintViolationException) {
            self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM audit_records'));
        }
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
    }

    /** Fresh schema creation and migration execution must agree on the exact physical target.
     * @return iterable<string, array{string}> Public creation routes that supply the composite unique index.
     */
    public static function toolModes(): iterable
    {
        yield 'schema creation command' => ['schema'];
        yield 'generated native migration' => ['migration'];
        yield 'legacy table after reviewed migration' => ['upgraded-legacy'];
    }

    /** Keep metadata composite while SQLite's physical primary key generates the integer component.
     * @param string $mode Public schema creation route.
     * @return void
     * @throws \Exception If schema creation or introspection fails.
     */
    #[DataProvider('toolModes')]
    public function testPhysicalSchemaAndFollowUpDiffsStayConsistent(string $mode): void
    {
        $this->createAuditSchema($mode);
        $connection = $this->project->getDefaultManager()->getConnection();
        $table = $connection->createSchemaManager()->introspectTable('audit_records');
        self::assertSame(['id'], $table->getPrimaryKey()->getColumns());
        self::assertTrue($table->getColumn('id')->getAutoincrement());
        self::assertTrue($table->getColumn('file_id')->getNotnull());
        self::assertSame(['id', 'file_id'], $table->getIndex('audit_records__commonorm_identifier')->getColumns());
        self::assertTrue($table->getIndex('audit_records__commonorm_identifier')->isUnique());
        self::assertStringContainsString('AUTOINCREMENT', $connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'audit_records'"));
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
        $this->command('orm:validate-schema');
        $this->command('migrations:diff', ['--allow-empty-diff' => true]);
        self::assertCount($mode === 'schema' ? 0 : 1, glob($this->configuration->migrationDirectory.'/*.php'));
    }

    /** Legacy insertion compatibility does not conceal the missing full-identifier unique index.
     * @return void
     * @throws \Exception If migration generation, execution, or data verification fails.
     */
    public function testLegacySchemaDifferenceAppearsInAReviewedMigration(): void
    {
        $this->createAuditSchema('legacy');
        $connection = $this->project->getDefaultManager()->getConnection();
        $class = $this->generated('entities\\AuditRecord');
        $model = $this->newAudit(81, 'retained legacy row');
        $class::getRepository()->save($model);
        $provider = new SchemaProvider($this->project);
        self::assertNotSame([], $provider->getUpdateSql());
        $this->command('migrations:diff');
        $files = glob($this->configuration->migrationDirectory.'/*.php');
        self::assertCount(1, $files);
        self::assertStringContainsString('CREATE UNIQUE INDEX audit_records__commonorm_identifier ON audit_records (id, file_id)', file_get_contents($files[0]));
        // Inspect generation before execution: it must not silently apply the index or alter existing IDs.
        self::assertFalse($connection->createSchemaManager()->introspectTable('audit_records')->hasIndex('audit_records__commonorm_identifier'));
        self::assertSame($model->getId(), $connection->fetchOne('SELECT id FROM audit_records WHERE file_id = 81'));
        $this->command('migrations:migrate');
        self::assertSame([], $provider->getUpdateSql());
        self::assertSame('retained legacy row', $class::getRepository()->query()->filterById($model->getId())->filterByFileId(81)->requireOne()->getDetails());
        $this->command('migrations:diff', ['--allow-empty-diff' => true]);
        self::assertCount(1, glob($this->configuration->migrationDirectory.'/*.php'));
    }

    /** Supplied integer IDs remain supported and advance SQLite's native sequence.
     * @return void
     * @throws \Exception If persistence or sequence verification fails.
     */
    public function testExplicitIdentifiersAndGeneratedSequence(): void
    {
        $this->createAuditSchema('schema');
        $class = $this->generated('entities\\AuditRecord');
        $repository = $class::getRepository();
        $repository->save($this->newAudit(91, 'explicit')->setId(500));
        $generated = $this->newAudit(91, 'generated');
        $repository->save($generated);
        self::assertGreaterThan(500, $generated->getId());
        self::assertSame(2, $repository->query()->count());
        $this->expectException(UniqueConstraintViolationException::class);
        $repository->save($this->newAudit(92, 'same ID, different file')->setId(500));
    }

    /** INTEGER PRIMARY KEY generates IDs even when a legacy table does not request non-reuse.
     * @return void
     * @throws \Exception If independent DDL or generated repository execution fails.
     */
    public function testLegacyIntegerPrimaryKeyDoesNotRequireAutoincrementKeyword(): void
    {
        $connection = $this->project->getDefaultManager()->getConnection();
        $sql = str_replace(' AUTOINCREMENT', '', file_get_contents(__DIR__.'/Fixtures/audit/legacy.sqlite.sql'));
        $connection->executeStatement($sql);
        $class = $this->generated('entities\\AuditRecord');
        $model = $this->newAudit(101, 'native rowid');
        $class::getRepository()->save($model);
        self::assertGreaterThan(0, $model->getId());
        self::assertSame('native rowid', $class::getRepository()->query()->filterById($model->getId())->filterByFileId(101)->requireOne()->getDetails());
        self::assertStringNotContainsString('AUTOINCREMENT', $connection->fetchOne("SELECT sql FROM sqlite_master WHERE name = 'audit_records'"));
    }

    /** An insert rejected by SQLite leaves the generated ID unset and does not create an audit row.
     * @return void
     * @throws \Exception If schema setup or verification fails unexpectedly.
     */
    public function testFailedInsertDoesNotAssignAnId(): void
    {
        $this->createAuditSchema('schema');
        $class = $this->generated('entities\\AuditRecord');
        $model = (new $class())->setFileId(111);
        try {
            $class::getRepository()->save($model);
            self::fail('Missing required audit values must reject insertion.');
        } catch (NotNullConstraintViolationException) {
            self::assertNull($model->getId());
            self::assertSame(0, $class::getRepository()->query()->count());
        }
    }

    /** The non-generated member of the complete identifier remains required by the database.
     * @return void
     * @throws \Exception If schema setup or verification fails unexpectedly.
     */
    public function testMissingFileIdentifierIsRejectedWithoutAssigningAnId(): void
    {
        $this->createAuditSchema('schema');
        $class = $this->generated('entities\\AuditRecord');
        $model = $this->newAudit(111, 'missing file')->setFileId(null);
        try {
            $class::getRepository()->save($model);
            self::fail('A complete identifier requires the file component.');
        } catch (NotNullConstraintViolationException) {
            self::assertNull($model->getId());
            self::assertSame(0, $class::getRepository()->query()->count());
        }
    }

    /** Preserve identifier order when the generated component is declared after the assigned component.
     * @return void
     * @throws \Exception If XML editing, generation, or repository execution fails.
     */
    public function testGeneratedComponentCanFollowTheAssignedIdentifier(): void
    {
        $path = glob($this->configuration->mappingDirectory.'/*.dcm.xml')[0];
        $mapping = Xml::load($path);
        $entity = Xml::children($mapping->documentElement, 'entity')[0];
        $ids = Xml::children($entity, 'id');
        $entity->insertBefore($ids[1], $ids[0]);
        file_put_contents($path, $mapping->saveXML());
        $this->command('build');
        $this->createAuditSchema('schema');
        $manager = $this->project->getDefaultManager();
        $class = $this->generated('entities\\AuditRecord');
        self::assertSame(['fileId', 'id'], $manager->getClassMetadata($class)->getIdentifierFieldNames());
        $table = $manager->getConnection()->createSchemaManager()->introspectTable('audit_records');
        self::assertSame(['file_id', 'id'], $table->getIndex('audit_records__commonorm_identifier')->getColumns());
        $model = $this->newAudit(115, 'reverse identifier order');
        $class::getRepository()->save($model);
        self::assertGreaterThan(0, $model->getId());
        self::assertSame('reverse identifier order', $class::getRepository()->query()->filterById($model->getId())->filterByFileId(115)->requireOne()->getDetails());
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
    }

    /** PHP data-migration previews skip the generated repository insert on the runner's own connection.
     * @return void
     * @throws \Exception If migration generation or execution fails.
     */
    public function testDataMigrationGeneratedInsertHonorsDryRun(): void
    {
        $this->createAuditSchema('schema');
        $this->command('migrations:generate-data');
        $path = glob($this->configuration->migrationDirectory.'/*.php')[0];
        $class = '\\'.$this->generated('entities\\AuditRecord');
        $code = '$model = (new '.$class.'())->setFileId(116)->setDetails(\'data migration\')->setCreated(new \\DateTimeImmutable(\'2026-01-01\')); '
            .$class.'::getRepository($manager)->save($model);';
        file_put_contents($path, str_replace("throw new \\LogicException('Implement this data migration before executing it.');", $code, file_get_contents($path)));
        $this->command('migrations:migrate', ['--dry-run' => true]);
        $connection = $this->project->getDefaultManager()->getConnection();
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM audit_records'));
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
        $this->command('migrations:migrate');
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM audit_records'));
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
        $model = $class::getRepository()->query()->filterByFileId(116)->requireOne();
        self::assertGreaterThan(0, $model->getId());
    }

    /** A failure after a generated audit insert rolls back the row and leaves the data version pending.
     * @return void
     * @throws \Exception If migration setup or failure verification fails unexpectedly.
     */
    public function testFailedDataMigrationRollsBackGeneratedAuditInsert(): void
    {
        $this->createAuditSchema('schema');
        $this->command('migrations:generate-data');
        $path = glob($this->configuration->migrationDirectory.'/*.php')[0];
        $class = '\\'.$this->generated('entities\\AuditRecord');
        $code = '$model = (new '.$class.'())->setFileId(117)->setDetails(\'rolled-back migration\')->setCreated(new \\DateTimeImmutable(\'2026-01-01\')); '
            .$class.'::getRepository($manager)->save($model); throw new \\RuntimeException(\'Audit data migration failed.\');';
        file_put_contents($path, str_replace("throw new \\LogicException('Implement this data migration before executing it.');", $code, file_get_contents($path)));
        try {
            $this->command('migrations:migrate');
            self::fail('The data migration must propagate its deliberate failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Audit data migration failed.', $exception->getMessage());
            $connection = $this->project->getDefaultManager()->getConnection();
            self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM audit_records'));
            self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
        }
    }

    /** Retain an application-named full-identifier unique index instead of generating a redundant one.
     * @return void
     * @throws \Exception If generation or schema introspection fails.
     */
    public function testExistingCompositeUniqueIndexIsRetained(): void
    {
        $path = glob($this->configuration->mappingDirectory.'/*.dcm.xml')[0];
        $unique = '<unique-constraints><unique-constraint name="audit_pair" columns="id,file_id"/></unique-constraints>';
        file_put_contents($path, str_replace('</entity>', $unique.'</entity>', file_get_contents($path)));
        $this->command('build');
        $this->createAuditSchema('schema');
        $table = $this->project->getDefaultManager()->getConnection()->createSchemaManager()->introspectTable('audit_records');
        self::assertTrue($table->getIndex('audit_records__audit_pair')->isUnique());
        self::assertFalse($table->hasIndex('audit_records__commonorm_identifier'));
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
    }

    /** A reserved index name with different columns must fail before any table is created.
     * @return void
     * @throws \Exception If fixture setup fails unexpectedly.
     */
    public function testConflictingIdentifierIndexIsNotReplaced(): void
    {
        $path = glob($this->configuration->mappingDirectory.'/*.dcm.xml')[0];
        $index = '<indexes><index name="commonorm_identifier" columns="details"/></indexes>';
        file_put_contents($path, str_replace('</entity>', $index.'</entity>', file_get_contents($path)));
        $this->command('build');
        try {
            $this->createAuditSchema('schema');
            self::fail('A conflicting application index must not be overwritten.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('index name conflicts', $exception->getMessage());
            self::assertFalse($this->project->getDefaultManager()->getConnection()->createSchemaManager()->tablesExist(['audit_records']));
        }
    }

    /** Former package SQLite tables with a composite physical key migrate without changing existing IDs.
     * @return void
     * @throws \Exception If migration generation, execution, or row verification fails.
     */
    public function testOldCompositePhysicalKeyCanBeMigratedWithoutRenumbering(): void
    {
        $connection = $this->project->getDefaultManager()->getConnection();
        $connection->executeStatement(file_get_contents(__DIR__.'/Fixtures/audit/composite.sqlite.sql'));
        $class = $this->generated('entities\\AuditRecord');
        $repository = $class::getRepository();
        $repository->save($this->newAudit(121, 'old first')->setId(10));
        $repository->save($this->newAudit(122, 'old second')->setId(20));
        $this->command('migrations:diff');
        self::assertSame([10, 20], $connection->fetchFirstColumn('SELECT id FROM audit_records ORDER BY id'));
        $this->command('migrations:migrate');
        self::assertSame([10, 20], $connection->fetchFirstColumn('SELECT id FROM audit_records ORDER BY id'));
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
        $model = $this->newAudit(123, 'new generated');
        $repository->save($model);
        self::assertGreaterThan(20, $model->getId());
        self::assertSame(3, $repository->query()->count());
    }

    /** A reviewed upgrade cannot silently renumber rows that reuse an ID across distinct file identifiers.
     * @return void
     * @throws \Exception If setup or verification fails unexpectedly.
     */
    public function testDuplicateIdsBlockPhysicalKeyUpgradeAndLeaveRowsIntact(): void
    {
        $connection = $this->project->getDefaultManager()->getConnection();
        $connection->executeStatement(file_get_contents(__DIR__.'/Fixtures/audit/composite.sqlite.sql'));
        $class = $this->generated('entities\\AuditRecord');
        $repository = $class::getRepository();
        $repository->save($this->newAudit(131, 'first pair')->setId(10));
        $repository->save($this->newAudit(132, 'second pair')->setId(10));
        $this->command('migrations:diff');
        try {
            $this->command('migrations:migrate');
            self::fail('SQLite global ID uniqueness must reject duplicated existing IDs.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame([10, 10], $connection->fetchFirstColumn('SELECT id FROM audit_records ORDER BY file_id'));
            self::assertSame('first pair', $repository->query()->filterById(10)->filterByFileId(131)->requireOne()->getDetails());
            self::assertSame('second pair', $repository->query()->filterById(10)->filterByFileId(132)->requireOne()->getDetails());
            self::assertSame(['id', 'file_id'], $connection->createSchemaManager()->introspectTable('audit_records')->getPrimaryKey()->getColumns());
            self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));
        }
    }

    /** Unsupported generated shapes must fail before an existing generated repository can be rewritten.
     * @param string $shape Invalid generated-field configuration to introduce.
     * @return void
     * @throws \Exception If fixture setup fails unexpectedly.
     */
    #[DataProvider('unsupportedGeneratedShapes')]
    public function testUnsupportedGeneratedComponentsStopGeneration(string $shape): void
    {
        $path = glob($this->configuration->mappingDirectory.'/*.dcm.xml')[0];
        $source = file_get_contents($path);
        $source = match ($shape) {
            'string' => str_replace('name="id" column="id" type="integer"', 'name="id" column="id" type="string"', $source),
            'multiple' => str_replace('<id name="fileId" column="file_id" type="integer"/>', '<id name="fileId" column="file_id" type="integer"><options><option name="commonormGenerated">true</option></options></id>', $source),
            'non-identifier' => str_replace(['<id name="id" column="id" type="integer">', '</id>'], ['<id name="id" column="id" type="integer"/><field name="unrelated" type="integer">', '</field>'], $source),
        };
        file_put_contents($path, $source);
        $repositoryPath = $this->configuration->sourceDirectory.'/repositories/base/AuditRecordRepositoryBase.php';
        $before = file_get_contents($repositoryPath);
        try {
            $this->command('build');
            self::fail('An unsupported generated component must be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('exactly one generated integer component', $exception->getMessage());
            self::assertSame($before, file_get_contents($repositoryPath));
        }
    }

    /** Exercise invalid native identity types, multiple generators, and a non-key generated field.
     * @return iterable<string, array{string}> Unsupported component shapes.
     */
    public static function unsupportedGeneratedShapes(): iterable
    {
        yield 'string component' => ['string'];
        yield 'two generated components' => ['multiple'];
        yield 'generated non-identifier' => ['non-identifier'];
    }

    /** Select independent SQL or execute the documented schema/migration CLI commands.
     * @param string $mode Supported fixture setup route.
     * @return void
     * @throws \Exception If DDL execution or a command fails.
     */
    private function createAuditSchema(string $mode): void
    {
        if ($mode === 'legacy') {
            $this->project->getDefaultManager()->getConnection()->executeStatement(file_get_contents(__DIR__.'/Fixtures/audit/legacy.sqlite.sql'));
        } elseif ($mode === 'schema') {
            $this->command('orm:schema-tool:create');
        } elseif ($mode === 'migration') {
            $this->command('migrations:diff', ['--from-empty-schema' => true]);
            $this->command('migrations:migrate');
        } elseif ($mode === 'upgraded-legacy') {
            $this->project->getDefaultManager()->getConnection()->executeStatement(file_get_contents(__DIR__.'/Fixtures/audit/legacy.sqlite.sql'));
            $this->command('migrations:diff');
            $this->command('migrations:migrate');
        } else {
            throw new \LogicException('Unknown audit schema mode '.$mode.'.');
        }
    }

    /** Construct a model exactly as an internal audit-writing workflow would, leaving its ID unassigned.
     * @param int $fileId Subject identifier retained by the audit record.
     * @param string $details Human-readable event text.
     * @return EntityInterface New generated audit model with an immutable timestamp.
     */
    private function newAudit(int $fileId, string $details): EntityInterface
    {
        $class = $this->generated('entities\\AuditRecord');
        return (new $class())->setFileId($fileId)->setDetails($details)->setCreated(new DateTimeImmutable('2026-01-01 12:00:00.123456'));
    }

    /** Execute the real CLI with fresh native migration-file discovery for every invocation.
     * @param string $name Registered command to execute.
     * @param array<string, mixed> $arguments Symfony argument/option payload.
     * @return CommandTester Successful command with inspectable output.
     * @throws \Exception If a command fails or its generated files are invalid.
     */
    private function command(string $name, array $arguments = []): CommandTester
    {
        $application = Application::create($this->configuration->root, $this->project);
        $tester = new CommandTester($application->find($name));
        self::assertSame(0, $tester->execute($arguments, ['interactive' => false]), $tester->getDisplay());
        return $tester;
    }
}
