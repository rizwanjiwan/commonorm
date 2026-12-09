<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Mapping\Xml;
use Symfony\Component\Console\Tester\CommandTester;

/** Cover source naming and MySQL import boundaries without requiring a live server. */
class ImportCompatibilityTest extends PackageTestCase
{
    /** Exercise original report names with both accepted default-naming forms and target rename choices.
     * @return iterable<string, array{string, bool, bool}> Source namespace, target renames, explicit underscore method.
     */
    public static function reportNamingCases(): iterable
    {
        yield 'namespaced defaults' => ['Example\\Legacy', false, false];
        yield 'namespaced explicit underscore' => ['Example\\Legacy', false, true];
        yield 'namespaced renamed defaults' => ['Example\\Legacy', true, false];
        yield 'namespaced renamed explicit underscore' => ['Example\\Legacy', true, true];
        yield 'unqualified defaults' => ['', false, false];
        yield 'unqualified explicit underscore' => ['', false, true];
        yield 'unqualified renamed defaults' => ['', true, false];
        yield 'unqualified renamed explicit underscore' => ['', true, true];
    }

    /** Source names in the report describe Propel classes, while mappings and PHP use target names.
     * Missing phpName values follow Propel's underscore rule, including lowercasing each word's
     * remaining letters. Explicit names keep their spelling, and unqualified names gain no backslash.
     * @param string $sourceNamespace Original Propel namespace, or empty when the attribute is omitted.
     * @param bool $rename Whether to override all target names through the real CLI option.
     * @param bool $explicitNaming Whether to declare the supported underscore naming method explicitly.
     * @return void
     * @throws \Exception If import, generation, or standard mapping validation fails.
     */
    #[DataProvider('reportNamingCases')]
    public function testReportRetainsSourceNamesIndependentlyOfTargetRenames(string $sourceNamespace, bool $rename, bool $explicitNaming): void
    {
        $attributes = $sourceNamespace === '' ? '' : ' namespace="'.$sourceNamespace.'"';
        if ($explicitNaming) { $attributes .= ' defaultPhpNamingMethod="underscore"'; }
        $path = $this->configuration->root.'/source-names.xml';
        file_put_contents($path, '<database name="default"'.$attributes.'>'
            .'<table name="labels_visitors"><column name="id" type="INTEGER" primaryKey="true"/></table>'
            .'<table name="labels_external_people"><column name="id" type="INTEGER" primaryKey="true"/></table>'
            .'<table name="labels_API_entries"><column name="id" type="INTEGER" primaryKey="true"/></table>'
            .'<table name="explicit_records" phpName="LegacyHTTPRecord"><column name="id" type="INTEGER" primaryKey="true"/></table>'
            .'</database>');
        $application = Application::create($this->configuration->root, $this->project);
        $import = new CommandTester($application->find('propel:import'));
        $arguments = ['schema' => $path];
        if ($rename) {
            $arguments['--rename'] = ['labels_visitors:AudienceLink', 'labels_external_people:ExternalAudience',
                'labels_API_entries:ApiEntry', 'explicit_records:CurrentRecord'];
        }
        self::assertSame(0, $import->execute($arguments, ['interactive' => false]), $import->getDisplay());
        $report = file_get_contents($this->configuration->root.'/propel-import-report.md');
        $sourcePrefix = $sourceNamespace === '' ? '' : $sourceNamespace.'\\';
        $targetPrefix = $this->configuration->namespace.'\\entities\\';
        $targetNames = ['labels_visitors' => $rename ? 'AudienceLink' : 'LabelsVisitors',
            'labels_external_people' => $rename ? 'ExternalAudience' : 'LabelsExternalPeople',
            'labels_API_entries' => $rename ? 'ApiEntry' : 'LabelsAPIEntries',
            'explicit_records' => $rename ? 'CurrentRecord' : 'LegacyHTTPRecord'];
        foreach (['labels_visitors' => 'LabelsVisitors', 'labels_external_people' => 'LabelsExternalPeople',
            'labels_API_entries' => 'LabelsApiEntries', 'explicit_records' => 'LegacyHTTPRecord'] as $table => $sourceName) {
            self::assertStringContainsString('| '.$table.' | '.$sourcePrefix.$sourceName.' | '.$targetPrefix.$targetNames[$table].' |', $report);
        }
        // Reporting must not change the existing target-naming contract or generated file ownership.
        foreach ((new MappingReader())->read($this->configuration) as $model) {
            self::assertSame($targetPrefix.$targetNames[$model->table], $model->class);
        }
        $build = new CommandTester($application->find('build'));
        self::assertSame(0, $build->execute([]), $build->getDisplay());
        foreach ($targetNames as $name) {
            self::assertFileExists($this->configuration->sourceDirectory.'/entities/'.$name.'.php');
        }
        self::assertSame(0, $build->execute(['--check' => true]), $build->getDisplay());
    }

    /** MySQL timestamp defaults are inferred only when the source context is known to use MySQL.
     * @param string $context Destination driver or source vendor marker.
     * @param bool $implicit Whether a required timestamp should inherit CURRENT_TIMESTAMP.
     * @return void
     * @throws \Exception If import or mapping validation fails.
     */
    #[DataProvider('timestampContexts')]
    public function testTimestampDefaultsPreserveExplicitAndNullableDefinitions(string $context, bool $implicit): void
    {
        if ($context === 'mysql-driver') {
            $this->configuration = new Configuration($this->configuration->root, $this->configuration->namespace, ['driver' => 'pdo_mysql']);
        }
        $vendor = $context === 'mysql-vendor' ? '<vendor type="mysql"><parameter name="Engine" value="InnoDB"/></vendor>' : '';
        $path = $this->configuration->root.'/source.xml';
        file_put_contents($path, '<database name="default"><table name="events" phpName="Event">'
            .'<column name="id" type="INTEGER" primaryKey="true"/>'
            .'<column name="required_time" type="TIMESTAMP" required="true"/>'
            .'<column name="optional_time" type="TIMESTAMP"/>'
            .'<column name="explicit_time" type="TIMESTAMP" required="true" defaultValue="2026-01-01 00:00:00"/>'
            .$vendor.'</table></database>');
        (new PropelImporter($this->configuration))->import($path, $this->configuration);
        $models = (new MappingReader())->read($this->configuration);
        $defaults = [];
        foreach ($models as $model) {
            foreach ($model->fields as $field) { $defaults[$field->column] = $field->options['default'] ?? null; }
        }
        self::assertSame($implicit ? 'CURRENT_TIMESTAMP' : null, $defaults['required_time']);
        self::assertNull($defaults['optional_time']);
        self::assertSame('2026-01-01 00:00:00', $defaults['explicit_time']);
    }

    /** Source vendor metadata can carry MySQL semantics into a SQLite destination.
     * @return iterable<string, array{string, bool}> Supported source contexts.
     */
    public static function timestampContexts(): iterable
    {
        yield 'SQLite without MySQL hints' => ['sqlite', false];
        yield 'MySQL destination driver' => ['mysql-driver', true];
        yield 'MySQL source vendor with SQLite destination' => ['mysql-vendor', true];
    }

    /** Only leftmost ordinary/unique/primary prefixes cover a foreign key; explicit names retain Propel's rules.
     * @return void
     * @throws \Exception If import or XML validation fails.
     */
    public function testImplicitIndexCoverageAndExplicitForeignKeyNames(): void
    {
        $path = $this->configuration->root.'/source.xml';
        file_put_contents($path, <<<'XML'
<database name="default">
  <table name="parents" phpName="ParentModel"><column name="id" type="INTEGER" primaryKey="true"/></table>
  <table name="children" phpName="Child">
    <column name="id" type="INTEGER" primaryKey="true"/>
    <column name="first_id" type="INTEGER"/><column name="second_id" type="INTEGER"/>
    <column name="unique_id" type="INTEGER"/><column name="fourth_id" type="INTEGER"/><column name="fifth_id" type="INTEGER"/>
    <foreign-key name="children_fk_pk" foreignTable="parents" phpName="PrimaryParent"><reference local="id" foreign="id"/></foreign-key>
    <foreign-key name="children_fk_first" foreignTable="parents" phpName="FirstParent"><reference local="first_id" foreign="id"/></foreign-key>
    <foreign-key name="children_fk_second" foreignTable="parents" phpName="SecondParent"><reference local="second_id" foreign="id"/></foreign-key>
    <foreign-key name="children_fk_unique" foreignTable="parents" phpName="UniqueParent"><reference local="unique_id" foreign="id"/></foreign-key>
    <foreign-key name="children_fk_repeat_fk_fourth" foreignTable="parents" phpName="FourthParent"><reference local="fourth_id" foreign="id"/></foreign-key>
    <foreign-key name="custom" foreignTable="parents" phpName="FifthParent"><reference local="fifth_id" foreign="id"/></foreign-key>
    <index name="first_second"><index-column name="first_id"/><index-column name="second_id"/></index>
    <unique name="unique_parent"><unique-column name="unique_id"/></unique>
    <vendor type="mysql"><parameter name="Engine" value="InnoDB"/></vendor>
  </table>
</database>
XML);
        (new PropelImporter($this->configuration))->import($path, $this->configuration);
        $mapping = Xml::load($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->configuration->namespace).'.entities.Child.dcm.xml');
        $entity = Xml::children($mapping->documentElement, 'entity')[0];
        $indexes = [];
        foreach (Xml::children(Xml::children($entity, 'indexes')[0], 'index') as $index) { $indexes[$index->getAttribute('name')] = $index->getAttribute('columns'); }
        self::assertSame(['first_second' => 'first_id,second_id', 'children_fi_second' => 'second_id', 'children_fk_repeat_fi_fourth' => 'fourth_id', 'fi_tom' => 'fifth_id'], $indexes);
        $constraints = [];
        foreach (Xml::children($entity, 'many-to-one') as $association) {
            $join = Xml::children($association, 'join-column')[0];
            $constraints[$join->getAttribute('name')] = $join->getAttribute('foreign-key-name');
        }
        self::assertSame('custom', $constraints['fifth_id']);
        self::assertSame('children_fk_repeat_fk_fourth', $constraints['fourth_id']);
    }

    /** A conflicting implicit name is reported before any editable mapping is written.
     * @return void
     * @throws \Exception If fixture creation fails unexpectedly.
     */
    public function testImplicitIndexCollisionStopsTheWholeImport(): void
    {
        $path = $this->configuration->root.'/conflict.xml';
        file_put_contents($path, '<database name="default"><table name="owners"><column name="id" type="INTEGER" primaryKey="true"/></table>'
            .'<table name="entries"><column name="id" type="INTEGER" primaryKey="true"/><column name="owner_id" type="INTEGER"/>'
            .'<foreign-key name="entries_fk_owner" foreignTable="owners"><reference local="owner_id" foreign="id"/></foreign-key>'
            .'<unique name="entries_fi_owner"><unique-column name="id"/></unique>'
            .'<vendor type="mysql"><parameter name="Engine" value="InnoDB"/></vendor></table></database>');
        try {
            (new PropelImporter($this->configuration))->import($path, $this->configuration);
            self::fail('An implicit index must not collide with a unique index name.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Conflicting implicit foreign-key index entries_fi_owner', $exception->getMessage());
            self::assertDirectoryDoesNotExist($this->configuration->mappingDirectory);
        }
    }
}
