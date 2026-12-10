<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\ORM\EntityManagerInterface;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\Scope;
use Tests\Support\CsvExportProbe;
use Tests\Support\CsvOutputStream;

/** Execute the documented export unchanged except for its fixture-specific application namespace. */
class BoundedCsvExportTest extends PackageTestCase
{
    private const string OUTPUT_URI = 'commonormcsv://export';
    private const string HEADER = "id,label,owner\r\n";
    private CsvExportProbe $probe;
    private EntityManagerInterface $writeManager;
    /** Fully qualified example function, unique to this test's generated application namespace. */
    private string $exportFunction;

    /** Build independent mappings on a file database so the export can own a separate connection.
     * @return void
     * @throws \Exception If generation, fixture persistence, stream registration, or example loading fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->probe = new CsvExportProbe();
        CsvOutputStream::$probe = $this->probe;
        self::assertTrue(stream_wrapper_register('commonormcsv', CsvOutputStream::class));
        $this->configuration = new Configuration($this->configuration->root, $this->configuration->namespace,
            ['driver' => 'pdo_sqlite', 'path' => $this->configuration->root.'/export.sqlite'],
            logger: new Logger('csv-test', [$this->probe]), environment: 'test');
        $this->project = new Project($this->configuration->root, $this->configuration);
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $definitions = [
            'Owner' => '<id name="id" type="integer"/><field name="label" type="string" length="120"/>',
            'ReportRow' => '<id name="id" type="integer"/><field name="tenantId" column="tenant_id" type="integer"/>'
                .'<field name="ownerId" column="owner_id" type="integer"/><field name="label" type="string" length="120"/>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $name => $content) {
            $table = $name === 'Owner' ? 'export_owners' : 'export_report_rows';
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, $table, $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $factory = file_get_contents(__DIR__.'/Fixtures/exports/EntityManagerFactory.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/EntityManagerFactory.php', str_replace('NAMESPACE', $this->configuration->namespace, $factory));
        $this->writeManager = $this->createSchema();
        $ownerClass = $this->generated('entities\\Owner');
        foreach ([101 => 'North', 202 => 'South', 303 => 'West', 404 => 'Unused'] as $id => $label) {
            $this->writeManager->persist((new $ownerClass())->setId($id)->setLabel($label));
        }
        // Interleaved tenants and gaps expose a lost authorization filter or incorrect cursor boundary.
        $this->saveReport(0, 1, 101, 'First, "quoted"');
        $this->saveReport(3, 2, 404, 'Hidden first');
        $this->saveReport(7, 1, 202, "Second\nline");
        $this->saveReport(11, 1, 101, 'Third\\path');
        $this->saveReport(15, 2, 404, 'Hidden middle');
        $this->saveReport(22, 1, 303, 'Fourth');
        $this->saveReport(30, 2, 404, 'Hidden later');
        $this->saveReport(40, 1, 202, 'Fifth');
        $this->saveReport(50, 2, 404, 'Hidden last');
        $this->writeManager->flush();
        $this->writeManager->clear();
        $this->probe->manager = null;
        $this->probe->clear();
        $example = file_get_contents(dirname(__DIR__).'/docs/examples/export-report-rows.php');
        $example = str_replace(['namespace App\\Export;', 'App\\Database\\'],
            ['namespace '.$this->configuration->namespace.'\\Export;', $this->configuration->namespace.'\\'], $example);
        $path = $this->configuration->root.'/export-report-rows.php';
        file_put_contents($path, $example);
        require $path;
        $this->exportFunction = $this->configuration->namespace.'\\Export\\exportReportRows';
    }

    /** Close fixture resources and remove only the stream wrapper and project owned by this test.
     * @return void
     */
    protected function tearDown(): void
    {
        if (isset($this->probe)) {
            $this->probe->manager?->close();
            $this->probe->manager?->getConnection()->close();
        }
        if (isset($this->writeManager)) {
            $this->writeManager->close();
            $this->writeManager->getConnection()->close();
        }
        CsvOutputStream::$probe = null;
        stream_wrapper_unregister('commonormcsv');
        parent::tearDown();
    }

    /** Three chunks, including a partial final chunk, export independent expected rows exactly once.
     * @return void
     * @throws \Exception If the example or fixture query fails.
     */
    public function testRowsAreWrittenInStableOrderBeforeLaterBatchesAreRead(): void
    {
        self::assertSame(5, $this->export());
        self::assertSame([
            ['id', 'label', 'owner'],
            ['0', 'First, "quoted"', 'North'],
            ['7', "Second\nline", 'South'],
            ['11', 'Third\\path', 'North'],
            ['22', 'Fourth', 'West'],
            ['40', 'Fifth', 'South'],
        ], $this->csvRows());
        self::assertSame([0, 7, 11, 11, 22, 40, 40], $this->probe->rootIds, 'Lookahead roots are hydrated again after the explicit per-batch clear.');
        self::assertSame([101, 202, 101, 303, 202], $this->probe->ownerIds);
        self::assertCount(3, $this->probe->rootReads);
        self::assertSame(0, $this->probe->rootReads[0]->writtenRows);
        self::assertSame(2, $this->probe->rootReads[1]->writtenRows);
        self::assertSame(4, $this->probe->rootReads[2]->writtenRows);
        self::assertLessThanOrEqual(5, $this->probe->peakManagedEntities);
        $this->assertQueryShape(3, 3, 1, 2);
        $this->assertReleased();
    }

    /** An exact batch multiple uses lookahead to stop without an empty SELECT or extra owner read.
     * @return void
     * @throws \Exception If the example fails.
     */
    public function testExactBatchMultipleNeedsNoFinalEmptyRead(): void
    {
        self::assertSame(4, $this->export(2));
        self::assertSame([3, 15, 30, 30, 50], $this->probe->rootIds);
        self::assertSame([404, 404], $this->probe->ownerIds, 'Repeated batch owner IDs must deduplicate.');
        $this->assertQueryShape(2, 2, 2, 2);
        $this->assertReleased();
    }

    /** Empty authorized input writes only the header and never requests related data.
     * @return void
     * @throws \Exception If the example fails.
     */
    public function testEmptyInputWritesAHeaderAndReleasesResources(): void
    {
        self::assertSame(0, $this->export(99));
        self::assertSame([['id', 'label', 'owner']], $this->csvRows());
        self::assertSame([], $this->probe->rootIds);
        $this->assertQueryShape(1, 0, 99, 2);
        $this->assertReleased();
    }

    /** A normal filesystem destination receives the same CSV as the observable test stream.
     * @return void
     * @throws \Exception If export or filesystem verification fails.
     */
    public function testOwnedFileContainsTheCompleteCsvAfterReturn(): void
    {
        $path = $this->configuration->root.'/report.csv';
        file_put_contents($path, 'Old export contents must be replaced.');
        self::assertSame(1, ($this->exportFunction)($this->project, $path, 1, 2, 1));
        self::assertSame(self::HEADER."0,\"First, \"\"quoted\"\"\",North\r\n", file_get_contents($path));
        self::assertFalse($this->probe->manager->isOpen());
        self::assertFalse($this->probe->manager->getConnection()->isConnected());
        self::assertSame(0, $this->probe->liveEntities());
    }

    /** Exercise cancellation before any data and within a later batch.
     * @return iterable<string, array{int, list<int>, list<int>}> Row cap, expected root IDs, and SQL limits.
     */
    public static function rowCaps(): iterable
    {
        yield 'before rows' => [0, [], []];
        yield 'inside first chunk' => [1, [0, 7], [2]];
        yield 'inside later chunk' => [3, [0, 7, 11, 11, 22], [3, 2]];
    }

    /** An explicit cap reduces the final SQL limit and exits without fetching a subsequent batch.
     * @param int $cap Maximum rows to emit.
     * @param list<int> $expectedIds Independently expected hydrated roots, including lookahead.
     * @param list<int> $limits Expected root SQL limits in order, including lookahead.
     * @return void
     * @throws \Exception If the example fails.
     */
    #[DataProvider('rowCaps')]
    public function testEarlyTerminationClosesOwnedResources(int $cap, array $expectedIds, array $limits): void
    {
        self::assertSame($cap, $this->export(maxRows: $cap));
        self::assertSame($expectedIds, $this->probe->rootIds);
        self::assertCount($cap + 1, $this->csvRows());
        $roots = $this->rootSelects();
        self::assertCount(count($limits), $roots);
        foreach ($limits as $index => $limit) { self::assertStringContainsString('LIMIT '.$limit, $roots[$index]->context['sql']); }
        $this->assertReleased();
    }

    /** Exercise writer ownership on successful completion, a row cap, and a later output failure.
     * @return iterable<string, array{int|null, bool, int}> Row cap, failure switch, and expected complete rows.
     */
    public static function ownershipExits(): iterable
    {
        yield 'success' => [null, false, 5];
        yield 'early termination' => [3, false, 3];
        yield 'output failure' => [null, true, 2];
    }

    /** A separate read manager must not flush, detach, or overwrite the caller's pending model changes.
     * @param int|null $maxRows Optional early return cap.
     * @param bool $failOutput Whether output fails after the first batch.
     * @param int $expectedRows Expected complete output rows before return or failure.
     * @return void
     * @throws \Exception If setup, export, or verification fails.
     */
    #[DataProvider('ownershipExits')]
    public function testPendingWritesAndStaticScopeRemainCallerOwned(?int $maxRows, bool $failOutput, int $expectedRows): void
    {
        $class = $this->generated('entities\\ReportRow');
        $saved = $class::getRepository($this->writeManager)->findPk(0);
        $saved->setLabel('Pending edit');
        $pending = (new $class())->setId(60)->setTenantId(1)->setOwnerId(101)->setLabel('Pending insert');
        $this->writeManager->persist($pending);
        $this->probe->clear();
        // These objects belong to the writer and are deliberately held by the test, not the export probe.
        $this->probe->rootIds = [];
        if ($failOutput) {
            $this->probe->failAfterWrites = 3;
            try { $this->export(); self::fail('The later output write must fail.'); }
            catch (RuntimeException $exception) { self::assertSame('Cannot write a complete CSV row.', $exception->getMessage()); }
        } else { self::assertSame($expectedRows, $this->export(maxRows: $maxRows)); }
        self::assertNotSame($this->writeManager, $this->probe->manager);
        self::assertNotSame($this->writeManager->getConnection(), $this->probe->manager->getConnection());
        self::assertSame($this->writeManager, Scope::manager());
        self::assertSame($this->writeManager, $this->project->getDefaultManager());
        self::assertTrue($this->writeManager->isOpen());
        self::assertTrue($this->writeManager->getConnection()->isConnected());
        self::assertTrue($this->writeManager->contains($saved));
        self::assertTrue($this->writeManager->contains($pending));
        self::assertSame('Pending edit', $saved->getLabel());
        self::assertTrue($this->writeManager->getUnitOfWork()->isScheduledForInsert($pending));
        self::assertSame('First, "quoted"', $this->csvRows()[1][1]);
        self::assertCount($expectedRows + 1, $this->csvRows());
        self::assertFalse($this->probe->manager->isOpen());
        self::assertFalse($this->probe->manager->getConnection()->isConnected());
        foreach ($this->probe->getRecords() as $record) {
            $sql = $record->context['sql'] ?? '';
            self::assertDoesNotMatchRegularExpression('/^(INSERT|UPDATE|DELETE)\b/i', $sql);
        }
        // A subsequent caller-owned flush establishes that export did not discard either pending change.
        $this->writeManager->flush();
        $this->writeManager->clear();
        self::assertSame('Pending edit', $class::getRepository($this->writeManager)->findPk(0)->getLabel());
        self::assertSame('Pending insert', $class::getRepository($this->writeManager)->findPk(60)->getLabel());
    }

    /** A caller transaction stays active while a dedicated connection exports committed rows.
     * @return void
     * @throws \Exception If transaction setup, export, or rollback fails.
     */
    public function testCallerTransactionRemainsActive(): void
    {
        $connection = $this->writeManager->getConnection();
        $connection->beginTransaction();
        try {
            self::assertSame(5, $this->export());
            self::assertTrue($connection->isTransactionActive());
            self::assertSame(1, $connection->getTransactionNestingLevel());
            $this->assertReleased();
        } finally { $connection->rollBack(); }
    }

    /** Cover header, first data row, and a failure after a completed batch.
     * @return iterable<string, array{int, int}> Successful stream writes before failure and expected root reads.
     */
    public static function outputFailures(): iterable
    {
        yield 'header' => [0, 0];
        yield 'first data row' => [1, 1];
        yield 'later batch' => [3, 2];
    }

    /** Failed output stops reads immediately, releases references, and never restarts the export.
     * @param int $successfulWrites Stream writes accepted before failure.
     * @param int $rootReads Expected root SELECT count at failure.
     * @return void
     * @throws \Exception If fixture verification fails.
     */
    #[DataProvider('outputFailures')]
    public function testOutputFailureDoesNotRetry(int $successfulWrites, int $rootReads): void
    {
        $this->probe->failAfterWrites = $successfulWrites;
        try { $this->export(); self::fail('The failed output must reject the export.'); }
        catch (RuntimeException $exception) { self::assertStringContainsString('CSV', $exception->getMessage()); }
        self::assertSame($successfulWrites, $this->probe->successfulWrites);
        self::assertCount($rootReads, $this->probe->rootReads);
        $this->assertReleased();
    }

    /** Supply incomplete header and data-row writes with independently expected output prefixes.
     * @return iterable<string, array{int, string, string, int}> Byte budget, failure message, written prefix, and root reads.
     */
    public static function shortWrites(): iterable
    {
        yield 'header' => [3, 'Cannot write the CSV header.', 'id,', 0];
        yield 'data row' => [strlen(self::HEADER) + 3, 'Cannot write a complete CSV row.', self::HEADER.'0,"', 1];
    }

    /** A stream that accepts only part of a header or row must not report a successful export.
     * @param int $byteBudget Maximum bytes the output accepts.
     * @param string $message Expected failure at the existing output boundary.
     * @param string $prefix Independently expected partial output.
     * @param int $rootReads Expected number of root reads before failure.
     * @return void
     * @throws \Exception If fixture verification fails.
     */
    #[DataProvider('shortWrites')]
    public function testPositiveShortWriteRejectsIncompleteOutput(int $byteBudget, string $message, string $prefix, int $rootReads): void
    {
        $this->probe->byteBudget = $byteBudget;
        try { $this->export(); self::fail('Partial CSV output must fail.'); }
        catch (RuntimeException $exception) { self::assertSame($message, $exception->getMessage()); }
        self::assertSame($prefix, $this->probe->output);
        self::assertCount($rootReads, $this->probe->rootReads);
        $this->assertReleased();
    }

    /** Buffered output can fail at the final flush even after every row was accepted.
     * @return void
     * @throws \Exception If fixture verification fails.
     */
    public function testFinalFlushFailureReleasesResources(): void
    {
        $this->probe->failFlush = true;
        try { $this->export(); self::fail('A failed flush must reject the export.'); }
        catch (RuntimeException $exception) { self::assertSame('Cannot flush CSV output.', $exception->getMessage()); }
        $this->assertReleased();
    }

    /** A missing related label has one explicit failure boundary, including after previous batches wrote.
     * @return void
     * @throws \Exception If fixture persistence or verification fails.
     */
    public function testMissingOwnerStopsAfterPreviouslyWrittenRows(): void
    {
        $this->saveReport(60, 1, 999, 'Missing owner');
        $this->writeManager->flush();
        $this->writeManager->clear();
        $this->probe->clear();
        try { $this->export(); self::fail('A missing required owner must fail.'); }
        catch (RuntimeException $exception) { self::assertSame('Missing export owner 999.', $exception->getMessage()); }
        self::assertCount(6, $this->csvRows());
        $this->assertReleased();
    }

    /** A database failure uses Doctrine's existing exception boundary and still closes output and reads.
     * @return void
     * @throws \Exception If fixture DDL or verification fails.
     */
    public function testQueryFailureReleasesOwnedResources(): void
    {
        $this->writeManager->getConnection()->executeStatement('DROP TABLE export_report_rows');
        try { $this->export(); self::fail('The missing source table must reject the export.'); }
        catch (\Doctrine\DBAL\Exception $exception) { self::assertStringContainsString('export_report_rows', $exception->getMessage()); }
        self::assertSame(self::HEADER, $this->probe->output);
        $this->assertReleased();
    }

    /** Opening failure must occur before manager creation, and factory failure must close opened output.
     * @return iterable<string, array{bool, bool, string}> Open/factory failure switches and expected message.
     */
    public static function initializationFailures(): iterable
    {
        yield 'output open' => [true, false, 'Cannot open CSV output.'];
        yield 'manager creation' => [false, true, 'Fixture read manager creation failed.'];
    }

    /** Initialization failures do not leave an open output stream or disturb the writer.
     * @param bool $failOpen Whether the output refuses opening.
     * @param bool $failFactory Whether the project factory rejects manager initialization.
     * @param string $message Expected existing exception message.
     * @return void
     * @throws \Exception If fixture verification fails.
     */
    #[DataProvider('initializationFailures')]
    public function testInitializationFailureCleansUp(bool $failOpen, bool $failFactory, string $message): void
    {
        $this->probe->failOpen = $failOpen;
        $this->probe->failFactory = $failFactory;
        try { $this->export(); self::fail('Initialization must reject the export.'); }
        catch (RuntimeException $exception) { self::assertSame($message, $exception->getMessage()); }
        self::assertNull($this->probe->manager);
        self::assertSame(!$failOpen, $this->probe->closed);
        self::assertSame($this->writeManager, Scope::manager());
        self::assertTrue($this->writeManager->isOpen());
    }

    /** Invalid sizing rejects before output is truncated or a manager is allocated.
     * @return iterable<string, array{int, int|null}> Rejected batch size and row cap.
     */
    public static function invalidSizes(): iterable
    {
        yield 'zero batch' => [0, null];
        yield 'negative batch' => [-1, null];
        yield 'overflowing lookahead' => [PHP_INT_MAX, null];
        yield 'negative cap' => [2, -1];
    }

    /** Invalid size options leave every resource untouched.
     * @param int $batchSize Rejected root batch size.
     * @param int|null $maxRows Rejected optional cap.
     * @return void
     * @throws \Exception If fixture verification fails.
     */
    #[DataProvider('invalidSizes')]
    public function testInvalidSizesFailBeforeOpeningOutput(int $batchSize, ?int $maxRows): void
    {
        try { $this->export(batchSize: $batchSize, maxRows: $maxRows); self::fail('Invalid sizing must fail.'); }
        catch (\InvalidArgumentException $exception) { self::assertStringContainsString('batch size', $exception->getMessage()); }
        self::assertNull($this->probe->manager);
        self::assertSame('', $this->probe->output);
        self::assertFalse($this->probe->closed);
    }

    /** Persist one independently specified report row without using column payload arrays.
     * @param int $id Immutable integer source key.
     * @param int $tenantId Authorized root partition.
     * @param int $ownerId Shared reference-label key.
     * @param string $label Literal output label, including CSV-special characters.
     * @return void
     * @throws \Exception If Doctrine cannot schedule this fixture entity.
     */
    private function saveReport(int $id, int $tenantId, int $ownerId, string $label): void
    {
        $class = $this->generated('entities\\ReportRow');
        $this->writeManager->persist((new $class())->setId($id)->setTenantId($tenantId)->setOwnerId($ownerId)->setLabel($label));
    }

    /** Invoke the exact documented algorithm with a generated namespace and real project factory.
     * @param int $tenantId Tenant whose authorized rows should be exported.
     * @param int $batchSize Requested root limit.
     * @param int|null $maxRows Optional early termination cap.
     * @return int Successfully written data rows.
     * @throws \Exception If the example rejects initialization, reading, or output.
     */
    private function export(int $tenantId = 1, int $batchSize = 2, ?int $maxRows = null): int
    {
        return ($this->exportFunction)($this->project, self::OUTPUT_URI, $tenantId, $batchSize, $maxRows);
    }

    /** Decode captured test output with PHP's independent CSV reader, including embedded newlines.
     * @return list<list<string|null>> Parsed header and data rows.
     */
    private function csvRows(): array
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            fwrite($stream, $this->probe->output);
            rewind($stream);
            $rows = [];
            while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) { $rows[] = $row; }
            return $rows;
        } finally { fclose($stream); }
    }

    /** Select root SQL records from DBAL's real traffic; log payload arrays remain at their framework boundary.
     * @return list<LogRecord> Root SELECTs in execution order.
     */
    private function rootSelects(): array
    {
        $roots = [];
        foreach ($this->probe->getRecords() as $record) {
            if (str_starts_with($record->context['sql'] ?? '', 'SELECT') && str_contains($record->context['sql'], 'FROM export_report_rows')) { $roots[] = $record; }
        }
        return $roots;
    }

    /** Verify count-free root bounds, cursor comparisons, authorization, and bounded owner-key parameters.
     * @param int $rootCount Expected root SELECTs.
     * @param int $ownerCount Expected related SELECTs.
     * @param int $tenantId Authorized tenant parameter required on every root read.
     * @param int $limit Expected returned-root bound; SQL includes one lookahead root.
     * @return void
     */
    private function assertQueryShape(int $rootCount, int $ownerCount, int $tenantId, int $limit): void
    {
        $owners = 0;
        foreach ($this->probe->getRecords() as $record) {
            $sql = $record->context['sql'] ?? '';
            self::assertStringNotContainsString('COUNT(', strtoupper($sql));
            self::assertStringNotContainsString('OFFSET', strtoupper($sql));
            if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'FROM export_owners')) {
                $owners++;
                self::assertLessThanOrEqual($limit, count($record->context['params']));
            }
        }
        self::assertSame($ownerCount, $owners);
        $roots = $this->rootSelects();
        self::assertCount($rootCount, $roots);
        foreach ($roots as $index => $record) {
            $sql = $record->context['sql'];
            self::assertStringContainsString('tenant_id = ?', $sql);
            self::assertSame($tenantId, array_values($record->context['params'])[0]);
            self::assertStringContainsString('ORDER BY', $sql);
            self::assertMatchesRegularExpression('/ORDER BY \w+\.id ASC/', $sql);
            self::assertStringContainsString('LIMIT '.($limit + 1), $sql);
            self::assertSame($index > 0, str_contains($sql, '.id > ?'));
            self::assertCount($index === 0 ? 1 : 2, $record->context['params']);
        }
    }

    /** Establish cleanup both between reads and at final return/failure, without memory-size thresholds.
     * @return void
     */
    private function assertReleased(): void
    {
        self::assertTrue($this->probe->closed);
        self::assertNotNull($this->probe->manager);
        self::assertFalse($this->probe->manager->isOpen());
        self::assertFalse($this->probe->manager->getConnection()->isConnected());
        self::assertSame(0, $this->probe->manager->getUnitOfWork()->size());
        self::assertSame(0, $this->probe->liveEntities());
        self::assertSame($this->writeManager, Scope::manager());
        self::assertTrue($this->writeManager->isOpen());
        self::assertTrue($this->writeManager->getConnection()->isConnected());
        foreach ($this->probe->rootReads as $snapshot) {
            self::assertSame(0, $snapshot->liveEntities, 'Previous root batches and related lookups must be unreachable before another root read.');
            self::assertSame(0, $snapshot->managedEntities);
        }
    }
}
