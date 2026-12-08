<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\ORM\Tools\SchemaValidator;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Mapping\Xml;
use rizwanjiwan\commonorm\Migration\SchemaProvider;

/** Checks the complete reference schema, original definitions, and actual Doctrine metadata loading. */
class SchemaImportTest extends PackageTestCase
{
    /** Preserve every source column, enum order/default, index, and foreign-key column.
     * @return void
     * @throws \Exception If import, schema creation, or metadata validation fails.
     */
    public function testCompleteReferenceSchemaAndStoredDefinitions(): void
    {
        $result = (new PropelImporter($this->configuration))->import(__DIR__.'/Fixtures/propel/reference.schema.xml', $this->configuration);
        self::assertSame(60, $result->tables);
        self::assertSame(548, $result->columns);
        self::assertSame(72, $result->enums);
        (new Generator($this->configuration))->build();
        $models = (new MappingReader())->read($this->configuration);
        self::assertCount(60, $models);
        $byTable = [];
        foreach ($models as $model) { $byTable[$model->table] = $model; }
        $source = Xml::load(__DIR__.'/Fixtures/propel/reference.schema.xml', false);
        foreach (Xml::children($source->documentElement, 'table') as $table) {
            $model = $byTable[$table->getAttribute('name')];
            $fields = [];
            foreach ($model->fields as $field) { $fields[$field->column] = $field; }
            foreach ($model->associations as $association) { $fields[$association->column] = $association; }
            self::assertCount(count(Xml::children($table, 'column')), $fields, $model->table);
            foreach (Xml::children($table, 'column') as $column) {
                $field = $fields[$column->getAttribute('name')];
                self::assertSame($column->getAttribute('required') !== 'true' && $column->getAttribute('primaryKey') !== 'true', $field->nullable, $model->table.'.'.$field->column);
                if ($column->getAttribute('type') === 'ENUM') {
                    $expected = [];
                    foreach (explode(',', $column->getAttribute('valueSet')) as $label) { $expected[] = trim($label); }
                    self::assertSame($expected, $field->labels(), $field->column);
                    if ($column->hasAttribute('default') || $column->hasAttribute('defaultValue')) {
                        $default = $column->hasAttribute('default') ? $column->getAttribute('default') : $column->getAttribute('defaultValue');
                        self::assertSame((string) array_search($default, $expected, true), $field->options['default']);
                    }
                }
            }
        }
        $manager = $this->createSchema();
        self::assertCount(60, $manager->getMetadataFactory()->getAllMetadata());
        self::assertSame([], (new SchemaValidator($manager))->validateMapping());
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
    }

    /** Keep application changes and regenerate bases deterministically, including check mode.
     * @return void
     * @throws \Exception If generation fails.
     */
    public function testRegenerationPreservesConcreteFilesAndCheckDoesNotWrite(): void
    {
        $this->buildReference();
        $generator = new Generator($this->configuration);
        $path = $this->configuration->sourceDirectory.'/entities/User.php';
        $original = file_get_contents($path)."\n// Application-owned addition.\n";
        file_put_contents($path, $original);
        self::assertSame([], $generator->build(true)->changedPaths);
        self::assertSame([], $generator->build()->changedPaths);
        self::assertSame($original, file_get_contents($path));
        $base = $this->configuration->sourceDirectory.'/entities/base/UserBase.php';
        unlink($base);
        self::assertContains($base, $generator->build(true)->changedPaths);
        self::assertFileDoesNotExist($base);
        $generator->build();
        self::assertFileExists($base);
    }

    /** Reject unsupported source behavior before writing partial mappings.
     * @return void
     */
    public function testUnknownPropelFeatureFailsWithoutPartialImport(): void
    {
        $path = $this->configuration->root.'/unsupported.xml';
        file_put_contents($path, '<database name="default"><table name="a" phpName="A"><column name="id" type="INTEGER" primaryKey="true"/><behavior name="timestampable"/></table></database>');
        try {
            (new PropelImporter($this->configuration))->import($path, $this->configuration);
            self::fail('Unsupported behavior must not be silently dropped.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('behavior', $exception->getMessage());
            self::assertDirectoryDoesNotExist($this->configuration->mappingDirectory);
        }
    }

    /** Prevent external XML entities from being interpreted during import.
     * @return void
     */
    public function testExternalEntitiesAreRejected(): void
    {
        $path = $this->configuration->root.'/external.xml';
        file_put_contents($path, '<!DOCTYPE database [<!ENTITY test SYSTEM "file:///etc/passwd">]><database>&test;</database>');
        $this->expectException(\InvalidArgumentException::class);
        Xml::load($path, false);
    }
}
