<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Mapping\Xml;

/** Cover MySQL import boundaries without requiring a live server for mapping-level checks. */
class ImportCompatibilityTest extends PackageTestCase
{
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
