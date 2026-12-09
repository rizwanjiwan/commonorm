<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Migration\SchemaProvider;

/** Preserve explicitly supplied temporal storage while reporting missing historical evidence. */
class TemporalImportTest extends PackageTestCase
{
    /** Mixed physical types retain nullability/defaults and immutable generated APIs on SQLite.
     * The expected storage choices come from frozen legacy SQL, not regenerated Propel output.
     * SQLite checks the public model contract; native MySQL checks the actual storage separately.
     * @return void
     * @throws \Exception If import, generation, schema creation, or persistence fails.
     */
    public function testExplicitTemporalStorageAndDefaultsRemainIndependent(): void
    {
        (new PropelImporter($this->configuration))->import(__DIR__.'/Fixtures/propel/temporal-legacy.schema.xml', $this->configuration);
        $models = (new MappingReader())->read($this->configuration);
        self::assertCount(1, $models);
        $model = $models[$this->generated('entities\\TemporalRecord')];
        foreach (['optional_datetime', 'plain_datetime', 'required_datetime', 'default_datetime', 'fixed_datetime'] as $column) {
            self::assertSame('datetime_immutable', $model->fieldByColumn($column)->type);
        }
        foreach (['optional_timestamp', 'required_timestamp', 'default_timestamp'] as $column) {
            self::assertSame('commonorm_timestamp', $model->fieldByColumn($column)->type);
        }
        foreach (['optional_datetime', 'plain_datetime', 'required_datetime', 'optional_timestamp', 'required_timestamp'] as $column) {
            self::assertArrayNotHasKey('default', $model->fieldByColumn($column)->options);
        }
        self::assertTrue($model->fieldByColumn('optional_datetime')->nullable);
        self::assertFalse($model->fieldByColumn('required_datetime')->nullable);
        self::assertSame('CURRENT_TIMESTAMP', $model->fieldByColumn('default_timestamp')->options['default']);
        self::assertSame('CURRENT_TIMESTAMP', $model->fieldByColumn('default_datetime')->options['default']);
        self::assertSame('2020-01-02 03:04:05', $model->fieldByColumn('fixed_datetime')->options['default']);
        (new Generator($this->configuration))->build();
        $manager = $this->createSchema();
        $class = $this->generated('entities\\TemporalRecord');
        $value = new DateTimeImmutable('2020-02-03 04:05:06');
        $precise = new DateTimeImmutable('2020-02-03 04:05:06.123456');
        $record = (new $class())->setId('one')->setRequiredDatetime($value)->setRequiredTimestamp($precise)
            ->setDefaultTimestamp($value)->setDefaultDatetime($value)->setFixedDatetime($value);
        $class::getRepository($manager)->save($record);
        $manager->clear();
        $loaded = $class::getRepository($manager)->query()->filterById('one')->requireOne();
        self::assertNull($loaded->getOptionalDatetime());
        self::assertNull($loaded->getPlainDatetime());
        self::assertNull($loaded->getOptionalTimestamp());
        self::assertEquals($value, $loaded->getRequiredDatetime());
        self::assertEquals($precise, $loaded->getRequiredTimestamp());
        self::assertSame([], (new SchemaProvider($this->project))->getUpdateSql());
    }

    /** Unqualified logical types and missing defaults produce actionable report and logger notices.
     * Explicit storage suppresses only the storage warning; it cannot establish an omitted default.
     * @return void
     * @throws \Exception If import or report inspection fails.
     */
    public function testMissingTemporalEvidenceIsReportedWithoutInferringDefaults(): void
    {
        $handler = new TestHandler();
        $configuration = new Configuration($this->configuration->root, $this->configuration->namespace, logger: new Logger('temporal-import', [$handler]));
        $path = $configuration->root.'/temporal.xml';
        file_put_contents($path, '<database name="default"><table name="events"><column name="id" type="INTEGER" primaryKey="true"/>'
            .'<column name="unknown_time" type="timestamp" required="true"/>'
            .'<column name="known_time" type="TIMESTAMP" sqlType="DATETIME" required="true"/>'
            .'<column name="complete_time" type="TIMESTAMP" sqlType="TIMESTAMP" required="true" default="CURRENT_TIMESTAMP"/>'
            .'</table></database>');
        (new PropelImporter($configuration))->import($path, $configuration);
        $report = file_get_contents($configuration->root.'/propel-import-report.md');
        self::assertStringContainsString('Column events.unknown_time has logical Propel TIMESTAMP without explicit physical storage.', $report);
        self::assertStringContainsString('The provisional commonorm_timestamp mapping requests MySQL TIMESTAMP', $report);
        self::assertStringContainsString('Column events.known_time has no explicit temporal default in XML.', $report);
        self::assertStringNotContainsString('Column events.known_time has logical', $report);
        self::assertStringNotContainsString('Column events.complete_time', $report);
        self::assertStringContainsString('index prefixes, and column collations', $report);
        self::assertStringContainsString('generator agreement only', $report);
        self::assertTrue($handler->hasRecordThatContains('Column events.unknown_time has logical', Level::Info));
        self::assertTrue($handler->hasRecordThatContains('Column events.known_time has no explicit temporal default', Level::Info));
        $models = (new MappingReader())->read($configuration);
        $model = $models[$this->generated('entities\\Events')];
        self::assertSame('commonorm_timestamp', $model->fieldByColumn('unknown_time')->type);
        self::assertArrayNotHasKey('default', $model->fieldByColumn('unknown_time')->options);
    }
}
