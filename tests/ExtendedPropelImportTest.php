<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Mapping\Xml;
use rizwanjiwan\commonorm\Migration\SchemaProvider;
use Symfony\Component\Console\Tester\CommandTester;

/** Cover supported legacy schema spellings and metadata without making the importer permissive. */
class ExtendedPropelImportTest extends PackageTestCase
{
    /** Independently exercise numeric declarations without database vendor settings masking their failures.
     * @return iterable<string, array{string, string, string, bool}> Logical type, SQL spelling, DBAL type, unsigned flag.
     */
    public static function numericDeclarations(): iterable
    {
        yield 'signed display width' => ['INTEGER', 'int(11)', 'integer', false];
        yield 'unsigned display width' => ['INTEGER', 'int(11) unsigned', 'integer', true];
        yield 'unsigned BIGINT display width' => ['BIGINT', 'bigint(20) unsigned', 'bigint', true];
        yield 'BIGINT overridden to unsigned INT' => ['BIGINT', 'int unsigned', 'integer', true];
        yield 'BIGINT overridden to signed INT width' => ['BIGINT', 'int(11)', 'integer', false];
        yield 'INTEGER overridden to unsigned BIGINT width' => ['integer', 'bigint(20) unsigned', 'bigint', true];
        yield 'INTEGER overridden to signed BIGINT' => ['INTEGER', 'bigint', 'bigint', false];
        yield 'lowercase integer' => ['integer', '', 'integer', false];
        yield 'mixed-case declaration' => ['Integer', 'INT(11) UNSIGNED', 'integer', true];
        yield 'physical FLOAT' => ['FLOAT', 'float', 'smallfloat', false];
        yield 'unsigned FLOAT' => ['FLOAT', 'float unsigned', 'smallfloat', true];
        yield 'lowercase FLOAT' => ['float', 'float unsigned', 'smallfloat', true];
        yield 'native FLOAT' => ['FLOAT', '', 'smallfloat', false];
        yield 'native DOUBLE' => ['DOUBLE', '', 'float', false];
    }

    /** Preserve the actual numeric storage type while accepting supported width/case spellings.
     * @param string $logical Propel logical type.
     * @param string $sql Explicit SQL declaration, or empty for a native type mapping.
     * @param string $expected Expected DBAL type.
     * @param bool $unsigned Expected unsigned option.
     * @return void
     * @throws \Exception If import or standard XML validation fails.
     */
    #[DataProvider('numericDeclarations')]
    public function testSupportedNumericDeclarations(string $logical, string $sql, string $expected, bool $unsigned): void
    {
        $path = $this->configuration->root.'/numeric.xml';
        file_put_contents($path, '<database name="default"><table name="samples" phpName="Sample"><column name="id" type="INTEGER" primaryKey="true"/>'
            .'<column name="value" type="'.$logical.'" sqlType="'.$sql.'"/></table></database>');
        (new PropelImporter($this->configuration))->import($path, $this->configuration);
        foreach ((new MappingReader())->read($this->configuration) as $model) {
            $field = $model->fieldByColumn('value');
            self::assertSame($expected, $field->type);
            self::assertSame($unsigned, $field->options['unsigned'] ?? false);
            self::assertSame(match ($expected) { 'bigint' => 'int|string', 'smallfloat', 'float' => 'float', default => 'int' }, $field->phpType());
        }
    }

    /** Effective integer widths drive generated methods, generated IDs, and related scalar accessors.
     * @return void
     * @throws \Exception If import, generation, persistence, or a foreign-key guarantee fails.
     */
    public function testIntegerOverridesPreserveGeneratedApiAndSqliteRelations(): void
    {
        $this->command('propel:import', ['schema' => __DIR__.'/Fixtures/propel/numeric-overrides.schema.xml']);
        $this->command('build');
        $this->command('orm:schema-tool:create');
        $manager = $this->project->getDefaultManager();
        $class = $this->generated('entities\\NumericRecord');
        $referenceClass = $this->generated('entities\\NumericReference');
        $query = $this->generated('query\\NumericRecordQuery');
        self::assertSame('int', (new \ReflectionMethod($class, 'getId'))->getReturnType()->getName());
        self::assertSame('int', (new \ReflectionMethod($referenceClass, 'getRecordId'))->getReturnType()->getName());
        self::assertInstanceOf(\ReflectionUnionType::class, (new \ReflectionMethod($class, 'getExternalId'))->getReturnType());
        self::assertStringContainsString('@param int|string|list<int|string>|null', (new \ReflectionMethod($query, 'filterByExternalId'))->getDocComment());
        $record = (new $class())->setExternalId('4294967296');
        self::assertSame(-2, $record->getSignedCount());
        $class::getRepository($manager)->save($record);
        self::assertIsInt($record->getId());
        $reference = (new $referenceClass())->setRecord($record);
        $referenceClass::getRepository($manager)->save($reference);
        self::assertNotNull($reference->getId());
        $id = $record->getId();
        $manager->clear();
        $loaded = $class::getRepository($manager)->query()->filterById($id)->filterByExternalId('4294967296')->requireOne();
        self::assertSame($id, $loaded->getId());
        self::assertSame('4294967296', (string) $loaded->getExternalId());
        $linked = $referenceClass::getRepository($manager)->query()->filterByRecordId($id)->requireOne();
        self::assertSame($loaded, $linked->getRecord());
        self::assertSame($id, $linked->getRecordId());
        $connection = $manager->getConnection();
        try {
            $connection->executeStatement('INSERT INTO numeric_references (record_id) VALUES (?)', [999]);
            self::fail('The overridden identifier must still have an active foreign key.');
        } catch (ForeignKeyConstraintViolationException) { self::assertSame(1, $connection->fetchOne('PRAGMA foreign_keys')); }
        $referenceClass::getRepository($manager)->remove($linked);
        $class::getRepository($manager)->remove($loaded);
        self::assertSame(0, $class::getRepository($manager)->query()->count());
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
        $this->command('build', ['--check' => true]);
    }

    /** Lowercase enums keep exact labels, every ordinal, both default spellings, and nullable columns.
     * Required-column validation remains the database's responsibility; invalid labels fail in setters.
     * @return void
     * @throws \Exception If mapping validation, enum conversion, or SQLite execution fails.
     */
    public function testLowercaseEnumsRetainLabelsOrdinalsDefaultsAndNullability(): void
    {
        $this->command('propel:import', ['schema' => __DIR__.'/Fixtures/propel/numeric-overrides.schema.xml']);
        $this->command('build');
        $this->command('orm:schema-tool:create');
        $manager = $this->project->getDefaultManager();
        $class = $this->generated('entities\\NumericRecord');
        $metadata = $manager->getClassMetadata($class);
        foreach (['state' => false, 'initialState' => false, 'optionalState' => true, 'optionalDefault' => true] as $name => $nullable) {
            $field = $metadata->getFieldMapping($name);
            self::assertSame(['Draft', 'Submitted', 'Archived'], $field->options['commonormEnumValues']);
            self::assertSame($nullable, $field->nullable);
        }
        self::assertSame(1, (int) $metadata->getFieldMapping('state')->options['default']);
        self::assertSame(0, (int) $metadata->getFieldMapping('initialState')->options['default']);
        self::assertSame(2, (int) $metadata->getFieldMapping('optionalDefault')->options['default']);
        self::assertArrayNotHasKey('default', $metadata->getFieldMapping('optionalState')->options);
        self::assertSame(['Draft', 'Submitted', 'Archived'], $class::STATE_VALUES);
        $record = new $class();
        self::assertSame($class::STATE_SUBMITTED, $record->getState());
        self::assertSame($class::INITIAL_STATE_DRAFT, $record->getInitialState());
        self::assertNull($record->getOptionalState());
        self::assertSame($class::OPTIONAL_DEFAULT_ARCHIVED, $record->getOptionalDefault());
        try {
            $record->setState('submitted');
            self::fail('Only type names are case-insensitive; enum labels remain exact.');
        } catch (\InvalidArgumentException) { self::assertSame($class::STATE_SUBMITTED, $record->getState()); }
        $repository = $class::getRepository($manager);
        $repository->save($record);
        $connection = $manager->getConnection();
        self::assertSame(['state' => 1, 'initial_state' => 0, 'optional_state' => null, 'optional_default' => 2],
            $connection->fetchAssociative('SELECT state, initial_state, optional_state, optional_default FROM numeric_records WHERE id = ?', [$record->getId()]));
        foreach ($class::STATE_VALUES as $ordinal => $label) {
            $record->setState($label)->setOptionalState($label)->setOptionalDefault(null);
            $repository->save($record);
            self::assertSame($ordinal, (int) $connection->fetchOne('SELECT state FROM numeric_records WHERE id = ?', [$record->getId()]));
            $manager->clear();
            $record = $repository->query()->filterByState($label)->filterByOptionalState($label)->requireOne();
            self::assertSame($label, $record->getState());
            self::assertSame($label, $record->getOptionalState());
            self::assertNull($record->getOptionalDefault());
        }
        $table = $connection->createSchemaManager()->introspectTable('numeric_records');
        self::assertTrue($table->getColumn('state')->getNotnull());
        self::assertFalse($table->getColumn('optional_state')->getNotnull());
        self::assertFalse($table->getColumn('optional_default')->getNotnull());
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
        $this->command('build', ['--check' => true]);
    }

    /** Generic scope/default/type combinations generate standard metadata and stable SQLite DDL.
     * @return void
     * @throws \Exception If import, generation, or SQLite schema execution fails.
     */
    public function testDatabaseDefaultsFulltextFlagsAndLowercaseFieldOptions(): void
    {
        $this->command('propel:import', ['schema' => __DIR__.'/Fixtures/propel/compatibility.schema.xml']);
        $this->command('build');
        $this->command('orm:schema-tool:create');
        $manager = $this->project->getDefaultManager();
        $document = $manager->getClassMetadata($this->generated('entities\\Document'));
        $author = $manager->getClassMetadata($this->generated('entities\\Author'));
        self::assertSame('InnoDB', $document->table['options']['engine']);
        self::assertSame('utf8mb4', $document->table['options']['charset']);
        self::assertSame('utf8mb4_bin', $document->table['options']['collation']);
        self::assertSame('utf8mb4_unicode_ci', $author->table['options']['collation']);
        self::assertSame(['fulltext'], $document->table['indexes']['search_text']['flags']);
        self::assertArrayNotHasKey('flags', $document->table['indexes']['created']);
        self::assertSame(['title', 'created'], $document->table['indexes']['title_created']['columns']);
        self::assertTrue($document->getFieldMapping('code')->options['fixed']);
        self::assertSame(10, $document->getFieldMapping('amount')->precision);
        self::assertSame(2, $document->getFieldMapping('amount')->scale);
        self::assertSame('CURRENT_TIMESTAMP', $document->getFieldMapping('created')->options['default']);
        self::assertSame('smallfloat', $document->getFieldMapping('factor')->type);
        $class = $this->generated('entities\\Document');
        $new = new $class();
        self::assertSame($class::STATUS_DRAFT, $new->getStatus());
        self::assertFalse($new->getEnabled());
        $provider = new SchemaProvider($this->project);
        $schema = $provider->createSchema();
        self::assertFalse($schema->getTable('documents')->getIndex('documents__search_text')->hasFlag('fulltext'));
        self::assertFalse($schema->getTable('labels')->getIndex('labels__name')->hasFlag('fulltext'));
        self::assertCount(1, $provider->getNotices(), 'Only the explicitly declared FULLTEXT index needs a SQLite substitution.');
        self::assertSame([], $provider->getUpdateSql());
        $report = file_get_contents($this->configuration->root.'/propel-import-report.md');
        self::assertStringContainsString('Index_type=FULLTEXT', $report);
        self::assertStringContainsString('document_labels', $report);
        $this->command('build', ['--check' => true]);
    }

    /** Each table overrides only its supplied vendor keys, and inert index hints are reported and logged.
     * @return void
     * @throws \Exception If supported vendor inheritance or metadata loading fails.
     */
    public function testTableVendorOverridesAndIndexHintLogging(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('import-test', [$handler]);
        $configuration = new Configuration($this->configuration->root, $this->configuration->namespace, logger: $logger);
        $path = $configuration->root.'/defaults.xml';
        file_put_contents($path, '<database name="default"><vendor type="mysql"><parameter name="Engine" value="InnoDB"/><parameter name="Charset" value="utf8mb4"/><parameter name="Collate" value="utf8mb4_unicode_ci"/></vendor>'
            .'<table name="overrides" phpName="OverrideModel"><column name="id" type="INTEGER" primaryKey="true"/><column name="created" type="timestamp" required="true"/>'
            .'<vendor type="mysql"><parameter name="Engine" value="MyISAM"/><parameter name="Charset" value="latin1"/><parameter name="Collate" value="latin1_bin"/><parameter name="Index_type" value="FULLTEXT"/></vendor></table>'
            .'<table name="inherits" phpName="InheritedModel"><column name="id" type="INTEGER" primaryKey="true"/><column name="created" type="timestamp" required="true"/></table></database>');
        (new PropelImporter($configuration))->import($path, $configuration);
        $models = (new MappingReader())->read($configuration);
        foreach ($models as $model) {
            $mapping = Xml::load($model->mappingPath);
            $entity = Xml::children($mapping->documentElement, 'entity')[0];
            $options = Xml::options($entity);
            $overrides = $model->table === 'overrides';
            self::assertSame($overrides ? 'MyISAM' : 'InnoDB', $options['engine']);
            self::assertSame($overrides ? 'latin1' : 'utf8mb4', $options['charset']);
            self::assertSame($overrides ? 'latin1_bin' : 'utf8mb4_unicode_ci', $options['collation']);
            self::assertArrayNotHasKey('default', $model->fieldByColumn('created')->options);
        }
        self::assertTrue($handler->hasRecordThatContains('Index_type=FULLTEXT', Level::Info));
        self::assertStringContainsString('table-level hint does not change index types', file_get_contents($configuration->root.'/propel-import-report.md'));
    }

    /** Junction flags must retain explicit entities, complete derived identifiers, and actual foreign keys.
     * @return void
     * @throws \Exception If persistence, querying, or a constraint check fails unexpectedly.
     */
    public function testJunctionEntitiesPersistWithTheirCompleteKeysAndForeignKeys(): void
    {
        $this->command('propel:import', ['schema' => __DIR__.'/Fixtures/propel/compatibility.schema.xml']);
        $this->command('build');
        $this->command('orm:schema-tool:create');
        $authorClass = $this->generated('entities\\Author');
        $documentClass = $this->generated('entities\\Document');
        $labelClass = $this->generated('entities\\Label');
        $linkClass = $this->generated('entities\\DocumentLabel');
        $author = (new $authorClass())->setName('Author');
        $authorClass::getRepository()->save($author);
        $document = (new $documentClass())->setAuthor($author)->setTitle('Example title')->setBody('Searchable body')
            ->setCode('DOC00001')->setCreated(new DateTimeImmutable('2026-01-01'));
        $documentClass::getRepository()->save($document);
        $label = (new $labelClass())->setName('Label');
        $labelClass::getRepository()->save($label);
        $link = (new $linkClass())->setDocument($document)->setLabel($label)->setCreated(new DateTimeImmutable('2026-01-01'));
        self::assertSame(1, $link->getWeight());
        $linkClass::getRepository()->save($link);
        $manager = $this->project->getDefaultManager();
        $connection = $manager->getConnection();
        $manager->clear();
        $loaded = $linkClass::getRepository()->query()->filterByDocumentId($document->getId())->filterByLabelId($label->getId())->requireOne();
        self::assertSame('Example title', $loaded->getDocument()->getTitle());
        self::assertSame(1.5, $loaded->getDocument()->getFactor());
        self::assertSame(2.25, $loaded->getDocument()->getUnsignedFactor());
        self::assertIsString($loaded->getDocument()->getAmount());
        self::assertSame(12.5, (float) $loaded->getDocument()->getAmount());
        self::assertSame(['document', 'label'], $manager->getClassMetadata($linkClass)->getIdentifierFieldNames());
        self::assertSame(['document_id', 'label_id'], $connection->createSchemaManager()->introspectTable('document_labels')->getPrimaryKey()->getColumns());
        try {
            $connection->executeStatement('INSERT INTO document_labels (document_id, label_id, weight, created) VALUES (?, ?, ?, ?)', [$document->getId(), $label->getId(), 1, '2026-01-01']);
            self::fail('The complete junction identifier must stay unique.');
        } catch (UniqueConstraintViolationException) { self::assertSame(1, $linkClass::getRepository()->query()->count()); }
        try {
            $connection->executeStatement('INSERT INTO document_labels (document_id, label_id, weight, created) VALUES (?, ?, ?, ?)', [$document->getId(), 999, 1, '2026-01-01']);
            self::fail('Junction foreign keys must remain active.');
        } catch (ForeignKeyConstraintViolationException) { self::assertSame(1, $connection->fetchOne('PRAGMA foreign_keys')); }
        $linkClass::getRepository()->remove($loaded);
        self::assertSame(0, $linkClass::getRepository()->query()->count());
    }

    /** Existing strict failure boundaries still reject unknown settings, malformed attributes, and unsafe SQL.
     * @return iterable<string, array{string, string}> Source schema and expected error fragment.
     */
    public static function unsupportedFeatures(): iterable
    {
        yield 'database vendor parameter' => ['<database name="default"><vendor type="mysql"><parameter name="Unknown" value="x"/></vendor><table name="a"><column name="id" type="INTEGER" primaryKey="true"/></table></database>', 'vendor parameter Unknown'];
        yield 'invalid table index hint' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" primaryKey="true"/><vendor type="mysql"><parameter name="Index_type" value="SPATIAL"/></vendor></table></database>', 'index type'];
        yield 'FULLTEXT unique index' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" primaryKey="true"/><column name="name" type="VARCHAR" size="80"/><unique name="u"><unique-column name="name"/><vendor type="mysql"><parameter name="Index_type" value="FULLTEXT"/></vendor></unique></table></database>', 'index type'];
        yield 'misspelled type attribute' => ['<database name="default"><table name="a"><column name="id" ype="BIGINT" sqlType="bigint(20) unsigned" primaryKey="true"/></table></database>', 'attribute ype'];
        yield 'unsafe SQL' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" sqlType="int unsigned; DROP TABLE a" primaryKey="true"/></table></database>', 'SQL type'];
        yield 'unsupported modifier' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" sqlType="int(11) unsigned zerofill" primaryKey="true"/></table></database>', 'SQL type'];
        yield 'string to integer override' => ['<database name="default"><table name="a"><column name="id" type="VARCHAR" sqlType="int unsigned" primaryKey="true"/></table></database>', 'SQL type'];
        yield 'enum to integer override' => ['<database name="default"><table name="a"><column name="id" type="enum" valueSet="Draft,Submitted" sqlType="bigint" primaryKey="true"/></table></database>', 'SQL type'];
        yield 'float to integer override' => ['<database name="default"><table name="a"><column name="id" type="FLOAT" sqlType="int" primaryKey="true"/></table></database>', 'SQL type'];
        yield 'temporal precision is unsupported' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" primaryKey="true"/><column name="created" type="TIMESTAMP" sqlType="datetime(6)"/></table></database>', 'SQL type'];
        yield 'temporal SQL fragments are unsupported' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" primaryKey="true"/><column name="created" type="TIMESTAMP" sqlType="timestamp DEFAULT CURRENT_TIMESTAMP"/></table></database>', 'SQL type'];
        yield 'unrelated temporal override' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" primaryKey="true"/><column name="created" type="VARCHAR" sqlType="datetime"/></table></database>', 'SQL type'];
        yield 'unknown lowercase enum default' => ['<database name="default"><table name="a"><column name="id" type="INTEGER" primaryKey="true"/><column name="state" type="enum" valueSet="Draft,Submitted" default="Unknown"/></table></database>', 'enum default'];
        yield 'invalid junction flag' => ['<database name="default"><table name="a" isCrossRef="perhaps"><column name="id" type="INTEGER" primaryKey="true"/></table></database>', 'isCrossRef'];
    }

    /** Invalid input cannot leave partial mappings after the supported feature set expands.
     * @param string $xml Unsupported source fixture.
     * @param string $message Expected exception fragment.
     * @return void
     * @throws \Exception If fixture setup fails unexpectedly.
     */
    #[DataProvider('unsupportedFeatures')]
    public function testUnsupportedFeaturesStillFailBeforeWrites(string $xml, string $message): void
    {
        $path = $this->configuration->root.'/invalid.xml';
        file_put_contents($path, $xml);
        try {
            (new PropelImporter($this->configuration))->import($path, $this->configuration);
            self::fail('Unsupported features must not be silently accepted.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
            self::assertDirectoryDoesNotExist($this->configuration->mappingDirectory);
            self::assertFileDoesNotExist($this->configuration->root.'/propel-import-report.md');
        }
    }

    /** Execute the public CLI so mapping and generated PHP ownership follow the consuming workflow.
     * @param string $name Registered command.
     * @param array<string, mixed> $arguments Symfony argument/option payload.
     * @return CommandTester Successful command output.
     * @throws \Exception If a command fails.
     */
    private function command(string $name, array $arguments = []): CommandTester
    {
        $tester = new CommandTester(Application::create($this->configuration->root, $this->project)->find($name));
        self::assertSame(0, $tester->execute($arguments, ['interactive' => false]), $tester->getDisplay());
        return $tester;
    }
}
