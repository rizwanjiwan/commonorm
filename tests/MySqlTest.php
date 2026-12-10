<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Mapping\Xml;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Tester\CommandTester;

/** Opt-in tests create/drop only a uniquely named owned MySQL database; no application data is selected. */
#[Group('mysql')]
class MySqlTest extends PackageTestCase
{
    private ?Connection $admin = null;
    private ?string $databaseName = null;
    private bool $ownsDatabase = false;

    /** Allocate an isolated database using explicit test credentials and build the complete schema.
     * @return void
     * @throws \Exception If connection, creation, import, or generation fails.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1') { self::markTestSkipped('Set COMMONORM_MYSQL_TESTS=1 and explicit test connection settings to run isolated MySQL tests.'); }
        parent::setUp();
        $parameters = ['driver' => 'pdo_mysql', 'host' => getenv('COMMONORM_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('COMMONORM_MYSQL_PORT') ?: 3306), 'user' => getenv('COMMONORM_MYSQL_USER') ?: 'commonorm',
            'password' => getenv('COMMONORM_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4'];
        $this->admin = DriverManager::getConnection($parameters);
        $this->databaseName = 'commonorm_test_'.getmypid().'_'.bin2hex(random_bytes(5));
        try {
            $this->admin->executeStatement('CREATE DATABASE '.$this->admin->quoteIdentifier($this->databaseName).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $this->ownsDatabase = true;
            $parameters['dbname'] = $this->databaseName;
            $this->configuration = new Configuration($this->configuration->root, $this->configuration->namespace, $parameters);
            $this->project = new Project($this->configuration->root, $this->configuration);
            $this->buildReference();
            // EntityInterface return types can load repository/query classes during metadata loading.
            // Install application-owned searches before that first load, as a real consumer would.
            $template = file_get_contents(__DIR__.'/Fixtures/queries/UserQuery.php.tpl');
            file_put_contents($this->configuration->sourceDirectory.'/query/UserQuery.php', str_replace('NAMESPACE', $this->configuration->namespace, $template));
            $this->createSchema();
        } catch (\Throwable $exception) {
            $this->dropOwnedDatabase();
            throw $exception;
        }
    }

    /** Drop only the database whose creation this test recorded as successful.
     * @return void
     * @throws \Exception If owned-resource cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedDatabase(); }
        finally { parent::tearDown(); }
    }

    /** Compare every original column/key/index definition against actual MySQL introspection.
     * @return void
     * @throws \Exception If schema inspection fails.
     */
    public function testCompletePhysicalSchemaMatchesOriginalDefinitions(): void
    {
        $connection = $this->project->getDefaultManager()->getConnection();
        $schema = $connection->createSchemaManager()->introspectSchema();
        self::assertCount(60, $schema->getTables());
        $source = Xml::load(__DIR__.'/Fixtures/propel/reference.schema.xml', false);
        foreach (Xml::children($source->documentElement, 'table') as $definition) {
            $table = $schema->getTable($definition->getAttribute('name'));
            self::assertCount(count(Xml::children($definition, 'column')), $table->getColumns());
            foreach (Xml::children($definition, 'column') as $columnDefinition) {
                $column = $table->getColumn($columnDefinition->getAttribute('name'));
                self::assertSame($columnDefinition->getAttribute('required') === 'true' || $columnDefinition->getAttribute('primaryKey') === 'true', $column->getNotnull(), $table->getName().'.'.$column->getName());
                self::assertSame(str_contains(strtolower($columnDefinition->getAttribute('sqlType')), 'unsigned'), $column->getUnsigned(), $column->getName());
                self::assertSame($columnDefinition->getAttribute('autoIncrement') === 'true', $column->getAutoincrement(), $column->getName());
                if ($columnDefinition->hasAttribute('size')) { self::assertSame((int) $columnDefinition->getAttribute('size'), $column->getLength()); }
                if ($columnDefinition->getAttribute('type') === 'TIMESTAMP') {
                    $sqlType = $connection->fetchOne('SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$this->databaseName, $table->getName(), $column->getName()]);
                    self::assertSame('timestamp', $sqlType);
                }
                if ($columnDefinition->getAttribute('type') === 'ENUM') {
                    $sqlType = $connection->fetchOne('SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$this->databaseName, $table->getName(), $column->getName()]);
                    self::assertSame('tinyint', $sqlType);
                }
            }
            foreach (Xml::children($definition, 'index') as $indexDefinition) {
                $index = $table->getIndex($indexDefinition->getAttribute('name'));
                $columns = [];
                foreach (Xml::children($indexDefinition, 'index-column') as $column) { $columns[] = $column->getAttribute('name'); }
                self::assertSame($columns, $index->getColumns());
            }
            self::assertCount(count(Xml::children($definition, 'foreign-key')), $table->getForeignKeys());
        }
        self::assertTrue($schema->getTable('activity_stream')->getIndex('action')->hasFlag('fulltext'));
        self::assertSame(['id', 'file_id'], $schema->getTable('delete_log')->getPrimaryKey()->getColumns());
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql(), 'A fresh MySQL schema must not generate an immediate migration.');
    }

    /** Preserve the generated component of a composite key without changing the legacy table.
     * @return void
     * @throws \Exception If insert, hydration, update, or removal fails.
     */
    public function testCompositeGeneratedIdentifierRoundTrip(): void
    {
        $class = $this->generated('entities\\DeleteLog');
        $query = $this->generated('query\\DeleteLogQuery');
        $repository = $class::getRepository();
        $model = (new $class())->setFileId(999)->setQueuedBy('test')->setDetails('original')
            ->setReason($class::REASON_STAFFTRIGGER)->setCreated(new DateTimeImmutable('2026-01-01 10:00:00'));
        $repository->save($model);
        self::assertGreaterThan(0, $model->getId());
        $this->project->getDefaultManager()->clear();
        $loaded = $query::create()->filterById($model->getId())->filterByFileId(999)->requireOne();
        self::assertSame('StaffTrigger', $loaded->getReason());
        $loaded->setDetails('updated');
        $repository->save($loaded);
        self::assertSame(1, $query::create()->count());
        self::assertSame('updated', $this->project->getDefaultManager()->getConnection()->fetchOne('SELECT details FROM delete_log'));
        $repository->remove($loaded);
        self::assertSame(0, $query::create()->count());
    }

    /** Store enum labels as original ordinals while native typed queries remain usable.
     * @return void
     * @throws \Exception If persistence or query execution fails.
     */
    public function testEnumAndStringPrimaryKeyPersistence(): void
    {
        $userClass = $this->generated('entities\\User');
        $query = $this->generated('query\\UserQuery');
        $user = (new $userClass())->setName('MySQL')->setFirstName('MySQL')->setLastName('Test')->setEmail('mysql@example.test')
            ->setIsDeleted($userClass::IS_DELETED_TRUE)->setCreated(new DateTimeImmutable())->setUpdated(new DateTimeImmutable());
        $userClass::getRepository()->save($user);
        self::assertSame(1, (int) $this->project->getDefaultManager()->getConnection()->fetchOne('SELECT is_deleted FROM users'));
        self::assertSame(1, $query::create()->filterByIsDeleted($userClass::IS_DELETED_TRUE)->count());
        $adminClass = $this->generated('entities\\Admin');
        $adminQuery = $this->generated('query\\AdminQuery');
        $admin = (new $adminClass())->setEmail('admin@example.test')->setName('Admin')->setCreated(new DateTimeImmutable())->setUpdated(new DateTimeImmutable());
        $adminClass::getRepository()->save($admin);
        self::assertSame('Admin', $adminQuery::create()->filterByEmail('admin@example.test')->requireOne()->getName());
    }

    /** Custom compound predicates bind arrays/dates and retain generated filters on native MySQL.
     * @return void
     * @throws \Exception If generation customization, persistence, or query execution fails.
     */
    public function testCompoundConditionsAndTypedBindings(): void
    {
        $userClass = $this->generated('entities\\User');
        foreach (['Earlier' => '2026-01-01 12:00:00', 'Later' => '2026-01-03 12:00:00'] as $name => $created) {
            $user = (new $userClass())->setName($name)->setFirstName($name)->setLastName('Test')->setEmail(strtolower($name).'@example.test')
                ->setIsDeleted($userClass::IS_DELETED_FALSE)->setCreated(new DateTimeImmutable($created))->setUpdated(new DateTimeImmutable($created));
            $userClass::getRepository()->save($user);
        }
        $class = $this->generated('query\\UserQuery');
        $query = $class::create()->filterByNamesCreatedBefore(['Earlier', 'Later'], new DateTimeImmutable('2026-01-02 12:00:00'))
            ->filterByIsDeleted($userClass::IS_DELETED_FALSE);
        self::assertSame('Earlier', $query->requireOne()->getName());
        self::assertSame(1, $query->count());
        $copy = clone $query;
        $copy->filterByNamesCreatedBefore(['Later'], new DateTimeImmutable('2026-01-04 12:00:00'));
        self::assertSame('Later', $copy->requireOne()->getName());
        self::assertSame('Earlier', $query->requireOne()->getName());
        $copy->filterByNamesCreatedBefore([], new DateTimeImmutable('2026-01-04 12:00:00'));
        self::assertSame(0, $copy->count());
        $copy->filterByNamesCreatedBefore(["Earlier') OR 1=1 --"], new DateTimeImmutable('2026-01-04 12:00:00'));
        self::assertSame([], $copy->find());
    }

    /** Verify root pagination, filtered deletion, and fresh jobs on native MySQL rows.
     * Inherited execution also covers the independently retained legacy DDL.
     * @return void
     * @throws \Exception If generation, query execution, or persistence fails.
     */
    public function testPaginationDeletionAndJobBoundaries(): void
    {
        $userClass = $this->generated('entities\\User');
        foreach (['One', 'Two', 'Three', 'Four', 'Five'] as $name) {
            $model = (new $userClass())->setName($name)->setFirstName($name)->setLastName('Test')->setEmail(strtolower($name).'@example.test')
                ->setIsDeleted($userClass::IS_DELETED_FALSE)->setCreated(new DateTimeImmutable('2026-01-01'))->setUpdated(new DateTimeImmutable('2026-01-01'));
            $userClass::getRepository()->save($model);
        }
        $class = $this->generated('query\\UserQuery');
        $query = $class::create()->withPeers()->orderById();
        self::assertCount(1, $query->paginate(1, 2)->getResults());
        self::assertCount(2, $query->distinct()->paginate(1, 2)->getResults());
        $query->distinct(false)->withCollectionPagination();
        self::assertSame(5, $query->count());
        self::assertSame('Three', $query->paginate(2, 2)->getResults()[0]->getName());
        self::assertSame('Five', $query->paginate(99, 2, \rizwanjiwan\commonorm\Query\PaginationMode::PROPEL)->getResults()[0]->getName());
        self::assertCount(5, $query->paginate(0, 2, \rizwanjiwan\commonorm\Query\PaginationMode::PROPEL)->getResults());
        self::assertSame(2, $query->limit(2)->delete());
        $previous = $this->project->getDefaultManager();
        $fresh = $this->project->beginJob();
        self::assertSame($previous->getConnection(), $fresh->getConnection());
        self::assertFalse($previous->isOpen());
        self::assertSame(3, $class::create()->count());
    }

    /** The generic audit mapping retains MySQL's native composite key, full-pair foreign keys, and rollback.
     * This also runs against the independently created legacy database through the inherited suite.
     * @return void
     * @throws \Exception If generation, schema synchronization, persistence, or constraints fail unexpectedly.
     */
    public function testGenericAuditGeneratedIdentifiersPreserveMysqlGuarantees(): void
    {
        $template = file_get_contents(__DIR__.'/Fixtures/audit/AuditRecord.dcm.xml.tpl');
        $path = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->configuration->namespace).'.entities.AuditRecord.dcm.xml';
        file_put_contents($path, str_replace('NAMESPACE', $this->configuration->namespace, $template));
        $build = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        // Re-read the expanded mapping graph before asking the existing schema command to add the audit table.
        $manager = $this->project->beginJob();
        $schema = new CommandTester(Application::create($this->configuration->root, $this->project)->find('orm:schema-tool:update'));
        self::assertSame(0, $schema->execute(['--force' => true]), $schema->getDisplay());
        $class = $this->generated('entities\\AuditRecord');
        $repository = $class::getRepository($manager);
        $first = (new $class())->setFileId(201)->setDetails('first')->setCreated(new DateTimeImmutable('2026-01-01'));
        $second = (new $class())->setFileId(202)->setDetails('second')->setCreated(new DateTimeImmutable('2026-01-01'));
        $repository->save($first);
        $repository->save($second);
        self::assertGreaterThan(0, $first->getId());
        self::assertGreaterThan($first->getId(), $second->getId());
        self::assertNull($repository->query()->filterById($first->getId())->filterByFileId(202)->findOne());
        $connection = $manager->getConnection();
        $table = $connection->createSchemaManager()->introspectTable('audit_records');
        self::assertSame(['id', 'file_id'], $table->getPrimaryKey()->getColumns());
        self::assertTrue($table->getColumn('id')->getAutoincrement());
        self::assertFalse($table->hasIndex('audit_records__commonorm_identifier'));
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
        $connection->beginTransaction();
        try {
            $rolledBack = (new $class())->setFileId(203)->setDetails('rolled back')->setCreated(new DateTimeImmutable('2026-01-01'));
            $repository->save($rolledBack);
            self::assertGreaterThan($second->getId(), $rolledBack->getId());
            self::assertTrue($connection->isTransactionActive());
        } finally {
            $connection->rollBack();
        }
        $manager->clear();
        self::assertSame(2, $repository->query()->count());
        // MySQL's original composite key still permits an explicitly reused ID for a different file.
        $explicit = (new $class())->setId($first->getId())->setFileId(204)->setDetails('explicit pair')->setCreated(new DateTimeImmutable('2026-01-01'));
        $repository->save($explicit);
        self::assertSame('first', $repository->query()->filterById($first->getId())->filterByFileId(201)->requireOne()->getDetails());
        self::assertSame('explicit pair', $repository->query()->filterById($first->getId())->filterByFileId(204)->requireOne()->getDetails());
        $connection->executeStatement('CREATE TABLE audit_references (audit_id INT NOT NULL, audit_file_id INT NOT NULL, FOREIGN KEY (audit_id, audit_file_id) REFERENCES audit_records (id, file_id))');
        $connection->executeStatement('INSERT INTO audit_references (audit_id, audit_file_id) VALUES (?, ?)', [$first->getId(), 201]);
        try {
            $connection->executeStatement('INSERT INTO audit_references (audit_id, audit_file_id) VALUES (?, ?)', [$first->getId(), 202]);
            self::fail('An existing MySQL audit ID paired with the wrong file must be rejected.');
        } catch (ForeignKeyConstraintViolationException) {
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM audit_references'));
        }
        $repository->remove($repository->query()->filterById($second->getId())->filterByFileId(202)->requireOne());
        self::assertSame(2, $repository->query()->count());
    }

    /** Generated BIGINT filters keep native MySQL query state intact when shared validation rejects input.
     * The same checks run through the inherited independently created database setup.
     * @return void
     * @throws \Exception If generation, schema setup, valid execution, or validation verification fails.
     */
    public function testBigintComparisonValidationPreservesNativeMysqlQueries(): void
    {
        $directory = __DIR__.'/Fixtures/comparisons';
        $mapping = file_get_contents($directory.'/ComparisonRecord.dcm.xml.tpl');
        $path = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->configuration->namespace).'.entities.ComparisonRecord.dcm.xml';
        file_put_contents($path, str_replace('NAMESPACE', $this->configuration->namespace, $mapping));
        $build = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        // Install concrete fixture behavior before the new manager loads repository/query return types.
        $source = file_get_contents($directory.'/ComparisonRecordQuery.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/query/ComparisonRecordQuery.php', str_replace('NAMESPACE', $this->configuration->namespace, $source));
        $manager = $this->project->beginJob();
        $schema = new CommandTester(Application::create($this->configuration->root, $this->project)->find('orm:schema-tool:update'));
        self::assertSame(0, $schema->execute(['--force' => true]), $schema->getDisplay());
        $class = $this->generated('entities\\ComparisonRecord');
        $comparison = $this->generated('Comparison');
        self::assertSame('bigint', $manager->getClassMetadata($class)->getFieldMapping('id')->type);
        $repository = $class::getRepository($manager);
        foreach ([1 => 'Existing predicate', 2 => 'Existing predicate', 10 => 'Extra predicate', 20 => 'Other predicate'] as $id => $name) {
            $repository->save((new $class())->setId($id)->setName($name));
        }
        // Execute a broad search-sized ID list on MySQL and verify its compact ORM binding.
        $large = $repository->query()->filterById(range(1, 20000), $comparison::IN)->orderById()->limit(2);
        self::assertCount(1, $large->boundParameters());
        self::assertSame(4, $large->count());
        self::assertCount(2, $large->find());
        $excluded = clone $large;
        $excluded->filterById(['1', '2'], $comparison::NOT_IN);
        self::assertSame(10, $excluded->requireOne()->getId());
        self::assertSame(1, $large->requireOne()->getId());
        foreach ([$comparison::IN, $comparison::NOT_IN] as $operator) {
            $query = $repository->query()->filterByName('Existing predicate')->orderById();
            $control = clone $query;
            $before = $query->boundParameters()->toArray();
            try {
                $query->filterById([1, '2'], $operator);
                self::fail('Mixed BIGINT membership operands must be rejected before binding.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('homogeneous', $exception->getMessage());
                self::assertSame($before, $query->boundParameters()->toArray());
            }
            self::assertCount(2, $query->find());
            self::assertSame(2, $query->count());
            $copy = clone $query;
            $valid = $operator === $comparison::IN ? [2] : [1];
            $copy->filterById($valid, $operator);
            $control->filterById($valid, $operator);
            self::assertEquals($control->boundParameters()->toArray(), $copy->boundParameters()->toArray());
            self::assertSame(2, $copy->requireOne()->getId());
            self::assertSame(2, $query->count());

            $selection = $repository->query()->filterByName('%predicate', $comparison::LIKE)->orderById();
            $outer = $selection->boundParameters()->toArray();
            $selection->beginSelection()->filterById(1);
            $before = $selection->boundParameters()->toArray();
            try {
                $selection->filterById([1, '2'], $operator);
                self::fail('Rejected membership must not change active group ownership.');
            } catch (\InvalidArgumentException) {
                self::assertSame($before, $selection->boundParameters()->toArray());
            }
            $selection->finishSelection();
            self::assertSame(1, $selection->requireOne()->getId());
            $copy = clone $selection;
            $selection->beginSelection()->filterById(2)->finishSelection();
            self::assertSame(2, $selection->requireOne()->getId());
            self::assertSame(1, $copy->requireOne()->getId());
            $selection->clearSelection();
            self::assertSame($outer, $selection->boundParameters()->toArray());
            self::assertSame(4, $selection->count());
        }
        foreach ([$comparison::LIKE, $comparison::NOT_LIKE] as $operator) {
            $query = $repository->query()->filterByName('Existing predicate');
            $before = $query->boundParameters()->toArray();
            try {
                $query->filterById(1, $operator);
                self::fail('Numeric pattern operands must be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertSame($before, $query->boundParameters()->toArray());
            }
            self::assertSame(2, $query->count());
            $query->filterById('1%', $operator);
            self::assertSame(1, $query->count());
            self::assertSame($operator === $comparison::LIKE ? 1 : 2, $query->requireOne()->getId());
            $names = $repository->query()->filterByName('Existing predicat_', $operator);
            self::assertSame(2, $names->count());
        }
        $freshness = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $freshness->execute(['--check' => true]), $freshness->getDisplay());
    }

    /** Compare imported extensions with either upstream DDL or commonorm's own creation command.
     * @return iterable<string, array{bool}> Independent source selection for the added generic tables.
     */
    public static function extendedMysqlSources(): iterable
    {
        yield 'independent Propel SQL' => [true];
        yield 'commonorm schema command' => [false];
    }

    /** Frozen historical temporal shapes must match mappings without changing existing tables.
     * MySQL exposes both DATETIME and TIMESTAMP in one table. Requiredness adds no default.
     * A deliberately incorrect mapping must first fail artifact freshness. After rebuilding, its
     * physical drift must still block baseline recording without changing the existing table.
     * @return void
     * @throws \Exception If import, native inspection, or the baseline safeguard fails unexpectedly.
     */
    public function testFrozenMixedTemporalStorageAndBaselineGuard(): void
    {
        $application = Application::create($this->configuration->root, $this->project);
        $import = new CommandTester($application->find('propel:import'));
        self::assertSame(0, $import->execute(['schema' => __DIR__.'/Fixtures/propel/temporal-legacy.schema.xml']), $import->getDisplay());
        $build = new CommandTester($application->find('build'));
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        $manager = $this->project->beginJob();
        $connection = $manager->getConnection();
        $connection->executeStatement(file_get_contents(__DIR__.'/Fixtures/propel/temporal-legacy.mysql.sql'));
        $before = $connection->fetchAssociative('SHOW CREATE TABLE temporal_records');
        $provider = new SchemaProvider($this->project);
        self::assertSame([], $provider->getUpdateSql(), 'Frozen legacy SQL must match the reconciled mapping.');
        foreach (['optional_datetime', 'plain_datetime', 'required_datetime', 'optional_timestamp', 'required_timestamp', 'default_timestamp', 'default_datetime', 'fixed_datetime'] as $column) {
            $physical = $connection->fetchAssociative('SELECT DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['temporal_records', $column]);
            self::assertSame(str_contains($column, 'timestamp') ? 'timestamp' : 'datetime', $physical['DATA_TYPE']);
            self::assertSame(str_starts_with($column, 'optional_') || $column === 'plain_datetime' ? 'YES' : 'NO', $physical['IS_NULLABLE']);
            if (str_starts_with($column, 'default_')) {
                self::assertContains(strtolower($physical['COLUMN_DEFAULT']), ['current_timestamp', 'current_timestamp()']);
            } elseif ($column === 'fixed_datetime') {
                self::assertSame('2020-01-02 03:04:05', $physical['COLUMN_DEFAULT']);
            } else {
                self::assertNull($physical['COLUMN_DEFAULT']);
            }
        }
        // Generate a baseline artifact without applying any schema SQL, then introduce mapping drift.
        mkdir($this->configuration->migrationDirectory, 0775, true);
        $diff = new CommandTester(Application::create($this->configuration->root, $this->project)->find('migrations:diff'));
        self::assertSame(0, $diff->execute(['--from-empty-schema' => true], ['interactive' => false]), $diff->getDisplay());
        $files = glob($this->configuration->migrationDirectory.'/*.php');
        self::assertCount(1, $files);
        $version = $this->configuration->namespace.'\\migrations\\'.basename($files[0], '.php');
        $mappingPath = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\TemporalRecord')).'.dcm.xml';
        $document = Xml::load($mappingPath);
        foreach (Xml::children(Xml::children($document->documentElement, 'entity')[0], 'field') as $field) {
            if ($field->getAttribute('column') === 'required_datetime') {
                $field->setAttribute('type', 'commonorm_timestamp');
                $options = $document->createElementNS(Xml::XML_NAMESPACE, 'options');
                $default = $document->createElementNS(Xml::XML_NAMESPACE, 'option', 'CURRENT_TIMESTAMP');
                $default->setAttribute('name', 'default');
                $options->appendChild($default);
                $field->appendChild($options);
            }
        }
        $document->save($mappingPath);
        try {
            $provider->getUpdateSql();
            self::fail('Edited mappings must require a matching build before schema comparison.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('Run commonorm build', $exception->getMessage());
        }
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        $this->project->beginJob();
        $sql = implode("\n", $provider->getUpdateSql());
        self::assertStringContainsString('required_datetime', $sql);
        self::assertStringContainsString('TIMESTAMP', $sql);
        self::assertStringContainsString('CURRENT_TIMESTAMP', $sql);
        $baseline = new CommandTester(Application::create($this->configuration->root, $this->project)->find('propel:baseline'));
        try {
            $baseline->execute(['version' => $version], ['interactive' => false]);
            self::fail('Temporal storage/default drift must prevent baseline recording.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('Resolve differences before recording a baseline.', $exception->getMessage());
        }
        self::assertSame($before, $connection->fetchAssociative('SHOW CREATE TABLE temporal_records'));
        self::assertFalse($connection->createSchemaManager()->tablesExist(['doctrine_migration_versions']), 'Drift refusal must not create baseline version storage.');
    }

    /** Verify inherited options, exact numeric storage, mixed index kinds, and explicit junction entities.
     * @param bool $independent Whether to create the added tables from retained upstream Propel SQL.
     * @return void
     * @throws \Exception If import, generation, native DDL, or constraint verification fails.
     */
    #[DataProvider('extendedMysqlSources')]
    public function testExtendedPropelDefinitionsPreserveNativeMysqlSchema(bool $independent): void
    {
        $import = new CommandTester(Application::create($this->configuration->root, $this->project)->find('propel:import'));
        self::assertSame(0, $import->execute(['schema' => __DIR__.'/Fixtures/propel/compatibility.schema.xml']), $import->getDisplay());
        $build = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        $manager = $this->project->beginJob();
        $connection = $manager->getConnection();
        if ($independent) {
            $statements = json_decode(file_get_contents(__DIR__.'/Fixtures/propel/compatibility.mysql.statements.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach ($statements as $statement) { $connection->executeStatement($statement); }
        } else {
            $create = new CommandTester(Application::create($this->configuration->root, $this->project)->find('orm:schema-tool:update'));
            self::assertSame(0, $create->execute(['--force' => true]), $create->getDisplay());
        }
        self::assertSame(1, (int) $connection->fetchOne('SELECT @@FOREIGN_KEY_CHECKS'));
        $provider = new SchemaProvider($this->project);
        self::assertSame([], $provider->getUpdateSql(), 'Independent legacy DDL and generated target definitions must agree.');
        $schema = $connection->createSchemaManager()->introspectSchema();
        $documents = $schema->getTable('documents');
        self::assertSame('InnoDB', $documents->getOption('engine'));
        self::assertSame('utf8mb4_bin', $documents->getOption('collation'));
        self::assertSame('utf8mb4_unicode_ci', $schema->getTable('authors')->getOption('collation'));
        self::assertTrue($documents->getIndex('search_text')->hasFlag('fulltext'));
        self::assertSame(['title', 'body'], $documents->getIndex('search_text')->getColumns());
        self::assertSame(['title', 'created'], $documents->getIndex('title_created')->getColumns());
        self::assertFalse($documents->getIndex('created')->hasFlag('fulltext'));
        self::assertFalse($documents->getIndex('documents_fi_125144')->hasFlag('fulltext'));
        self::assertTrue($documents->getIndex('code_unique')->isUnique());
        self::assertFalse($documents->getIndex('code_unique')->hasFlag('fulltext'));
        self::assertFalse($schema->getTable('labels')->getIndex('name')->hasFlag('fulltext'));
        self::assertTrue($documents->getColumn('id')->getUnsigned());
        self::assertTrue($documents->getColumn('wide_id')->getUnsigned());
        self::assertFalse($documents->getColumn('signed_count')->getUnsigned());
        foreach (['factor' => false, 'unsigned_factor' => true] as $column => $unsigned) {
            $physical = $connection->fetchAssociative('SELECT DATA_TYPE, COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['documents', $column]);
            self::assertSame('float', $physical['DATA_TYPE']);
            self::assertSame($unsigned, str_contains($physical['COLUMN_TYPE'], 'unsigned'));
        }
        $junction = $schema->getTable('document_labels');
        self::assertSame(['document_id', 'label_id'], $junction->getPrimaryKey()->getColumns());
        self::assertCount(2, $junction->getForeignKeys());
        $authorClass = $this->generated('entities\\Author');
        $documentClass = $this->generated('entities\\Document');
        $labelClass = $this->generated('entities\\Label');
        $linkClass = $this->generated('entities\\DocumentLabel');
        $author = (new $authorClass())->setName('Author');
        $authorClass::getRepository()->save($author);
        $document = (new $documentClass())->setAuthor($author)->setTitle('Orchid example')->setBody('Orchid indexing regression')
            ->setCode('DOC00001')->setCreated(new DateTimeImmutable('2026-01-01'));
        $documentClass::getRepository()->save($document);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM documents WHERE MATCH(title, body) AGAINST(?)', ['Orchid']));
        $label = (new $labelClass())->setName('Label');
        $labelClass::getRepository()->save($label);
        $link = (new $linkClass())->setDocument($document)->setLabel($label)->setCreated(new DateTimeImmutable('2026-01-01'));
        $linkClass::getRepository()->save($link);
        $manager->clear();
        $loaded = $linkClass::getRepository()->query()->filterByDocumentId($document->getId())->filterByLabelId($label->getId())->requireOne();
        self::assertSame(1, $loaded->getWeight());
        self::assertSame(1.5, $loaded->getDocument()->getFactor());
        self::assertSame(2.25, $loaded->getDocument()->getUnsignedFactor());
        self::assertSame($documentClass::STATUS_DRAFT, $loaded->getDocument()->getStatus());
        self::assertFalse($loaded->getDocument()->getEnabled());
        try {
            $connection->executeStatement('INSERT INTO document_labels (document_id, label_id, weight, created) VALUES (?, ?, ?, ?)', [$document->getId(), $label->getId(), 1, '2026-01-01']);
            self::fail('The junction identifier must remain unique on MySQL.');
        } catch (UniqueConstraintViolationException) { self::assertSame(1, $linkClass::getRepository()->query()->count()); }
        try {
            $connection->executeStatement('INSERT INTO document_labels (document_id, label_id, weight, created) VALUES (?, ?, ?, ?)', [$document->getId(), 999, 1, '2026-01-01']);
            self::fail('Junction foreign keys must remain enabled on MySQL.');
        } catch (ForeignKeyConstraintViolationException) { self::assertSame(1, $linkClass::getRepository()->query()->count()); }
        $linkClass::getRepository()->remove($loaded);
        self::assertSame(0, $linkClass::getRepository()->query()->count());
        self::assertSame([], $provider->getUpdateSql());
        $freshness = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $freshness->execute(['--check' => true]), $freshness->getDisplay());
    }

    /** Explicit integer widths and lowercase enums agree with independent DDL and generated schemas.
     * Exercises both override directions, unsigned values, generated IDs, foreign keys, all enum
     * ordinals, zero/nonzero defaults, nullable values, and native NOT NULL enforcement.
     * @param bool $independent Whether the two added tables come from upstream Propel SQL.
     * @return void
     * @throws \Exception If public CLI execution, physical inspection, or persistence fails.
     */
    #[DataProvider('extendedMysqlSources')]
    public function testIntegerOverridesAndLowercaseEnumsPreserveNativeMysqlSchema(bool $independent): void
    {
        $import = new CommandTester(Application::create($this->configuration->root, $this->project)->find('propel:import'));
        self::assertSame(0, $import->execute(['schema' => __DIR__.'/Fixtures/propel/numeric-overrides.schema.xml']), $import->getDisplay());
        $build = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        $manager = $this->project->beginJob();
        $connection = $manager->getConnection();
        if ($independent) {
            $statements = json_decode(file_get_contents(__DIR__.'/Fixtures/propel/numeric-overrides.mysql.statements.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach ($statements as $statement) { $connection->executeStatement($statement); }
        } else {
            $create = new CommandTester(Application::create($this->configuration->root, $this->project)->find('orm:schema-tool:update'));
            self::assertSame(0, $create->execute(['--force' => true]), $create->getDisplay());
        }
        self::assertSame(1, (int) $connection->fetchOne('SELECT @@FOREIGN_KEY_CHECKS'));
        $provider = new SchemaProvider($this->project);
        self::assertSame([], $provider->getUpdateSql(), 'Explicit storage overrides must match independent Propel tables without a migration.');
        foreach (['numeric_records' => ['id' => 'int', 'external_id' => 'bigint', 'signed_count' => 'int'], 'numeric_references' => ['id' => 'bigint', 'record_id' => 'int']] as $table => $columns) {
            foreach ($columns as $column => $expected) {
                $physical = $connection->fetchAssociative('SELECT DATA_TYPE, COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
                self::assertSame($expected, $physical['DATA_TYPE']);
                self::assertSame($column !== 'signed_count', str_contains($physical['COLUMN_TYPE'], 'unsigned'));
            }
        }
        $class = $this->generated('entities\\NumericRecord');
        $referenceClass = $this->generated('entities\\NumericReference');
        self::assertSame('int', (new \ReflectionMethod($class, 'getId'))->getReturnType()->getName());
        self::assertSame('int', (new \ReflectionMethod($referenceClass, 'getRecordId'))->getReturnType()->getName());
        self::assertSame(['Draft', 'Submitted', 'Archived'], $class::STATE_VALUES);
        $record = (new $class())->setExternalId('18446744073709551615');
        self::assertSame(-2, $record->getSignedCount());
        self::assertSame($class::STATE_SUBMITTED, $record->getState());
        self::assertSame($class::INITIAL_STATE_DRAFT, $record->getInitialState());
        self::assertSame($class::OPTIONAL_DEFAULT_ARCHIVED, $record->getOptionalDefault());
        self::assertNull($record->getOptionalState());
        $repository = $class::getRepository($manager);
        $repository->save($record);
        self::assertIsInt($record->getId());
        $id = $record->getId();
        self::assertSame(['state' => 1, 'initial_state' => 0, 'optional_state' => null, 'optional_default' => 2],
            $connection->fetchAssociative('SELECT state, initial_state, optional_state, optional_default FROM numeric_records WHERE id = ?', [$id]));
        $reference = (new $referenceClass())->setRecord($record);
        $referenceClass::getRepository($manager)->save($reference);
        self::assertNotNull($reference->getId());
        $manager->clear();
        $loaded = $repository->query()->filterById($id)->filterByExternalId('18446744073709551615')->requireOne();
        self::assertSame('18446744073709551615', $loaded->getExternalId());
        $linked = $referenceClass::getRepository($manager)->query()->filterByRecordId($id)->requireOne();
        self::assertSame($loaded, $linked->getRecord());
        self::assertSame($id, $linked->getRecordId());
        foreach ($class::STATE_VALUES as $ordinal => $label) {
            $loaded->setState($label)->setOptionalState($label)->setOptionalDefault(null);
            $repository->save($loaded);
            self::assertSame($ordinal, (int) $connection->fetchOne('SELECT state FROM numeric_records WHERE id = ?', [$id]));
            $manager->clear();
            $loaded = $repository->query()->filterByState($label)->filterByOptionalState($label)->requireOne();
            self::assertSame($label, $loaded->getState());
            self::assertSame($label, $loaded->getOptionalState());
            self::assertNull($loaded->getOptionalDefault());
        }
        try {
            $connection->executeStatement('UPDATE numeric_records SET state = NULL WHERE id = ?', [$id]);
            self::fail('Required lowercase enums must retain their native NOT NULL constraint.');
        } catch (NotNullConstraintViolationException) { self::assertSame(1, $repository->query()->count()); }
        try {
            $connection->executeStatement('INSERT INTO numeric_references (record_id) VALUES (?)', [999]);
            self::fail('Physical integer overrides must retain enabled foreign keys.');
        } catch (ForeignKeyConstraintViolationException) { self::assertSame(1, (int) $connection->fetchOne('SELECT @@FOREIGN_KEY_CHECKS')); }
        // INT UNSIGNED retains its full 32-bit range; this is distinct from BIGINT's larger range.
        $connection->executeStatement('INSERT INTO numeric_records (id) VALUES (?)', [4294967295]);
        self::assertSame(4294967295, $repository->query()->filterById(4294967295)->requireOne()->getId());
        $linked = $referenceClass::getRepository($manager)->query()->filterByRecordId($id)->requireOne();
        $referenceClass::getRepository($manager)->remove($linked);
        $repository->remove($loaded);
        self::assertSame(1, $repository->query()->count());
        self::assertSame([], $provider->getUpdateSql());
        self::assertSame(0, $build->execute(['--check' => true]), $build->getDisplay());
    }

    /** Release only the database allocated by this test instance.
     * @return void
     * @throws \Doctrine\DBAL\Exception If the owned database cannot be removed.
     */
    private function dropOwnedDatabase(): void
    {
        if ($this->ownsDatabase && $this->admin !== null && $this->databaseName !== null) {
            $this->admin->executeStatement('DROP DATABASE '.$this->admin->quoteIdentifier($this->databaseName));
            $this->ownsDatabase = false;
        }
        $this->admin?->close();
    }
}
