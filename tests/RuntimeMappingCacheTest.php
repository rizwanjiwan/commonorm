<?php

declare(strict_types=1);

namespace Tests;

use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\MappingManifest;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

/** Independent processes share only mapping/generated files and Symfony's on-disk caches. */
class RuntimeMappingCacheTest extends PackageTestCase
{
    /** Prepare models without a manifest to exercise the backwards-compatible content cache.
     * Child processes cannot inherit readers, types, or managers. Manifest tests cover the fast path.
     * @return void
     * @throws \Exception If mapping generation fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->configuration->mappingDirectory);
        $this->writeMapping('Item', 'items');
        (new Generator($this->configuration))->build();
        unlink((new MappingManifest($this->configuration))->path());
    }

    /** A second process registers enums and serves metadata without either XML reader loading files.
     * @return void
     */
    public function testCrossRequestReusePreservesEnumsOwnedTablesAndMetadata(): void
    {
        $cold = $this->probe();
        $warm = $this->probe();
        self::assertTrue($cold['reader_loaded']);
        self::assertTrue($cold['xml_loaded']);
        self::assertTrue($cold['doctrine_xml_loaded']);
        self::assertFalse($warm['reader_loaded']);
        self::assertFalse($warm['xml_loaded']);
        self::assertFalse($warm['doctrine_xml_loaded']);
        self::assertSame($cold['fields'], $warm['fields']);
        self::assertSame($cold['enums'], $warm['enums']);
        self::assertSame([['new', 'done'], 1], array_values($warm['enums'])[0]);
        self::assertSame(['items' => true], $warm['tables']);
        self::assertFalse($warm['unrelated_owned']);
        self::assertTrue($warm['migration_owned']);
    }

    /** Content hashing detects an equal-size edit even when deployment preserves the file timestamp.
     * @return void
     */
    public function testContentEditInvalidatesSummaryAndDoctrineMetadata(): void
    {
        $this->probe();
        $path = $this->mappingPath('Item');
        $time = filemtime($path);
        file_put_contents($path, str_replace('length="80"', 'length="90"', file_get_contents($path)));
        touch($path, $time);
        $changed = $this->probe();
        self::assertTrue($changed['reader_loaded']);
        self::assertSame(90, $changed['fields'][$this->generated('entities\\Item').'::name']);
        self::assertFalse($this->probe()['reader_loaded']);
    }

    /** Adding, renaming, and deleting catalog entries invalidate the summary, including empty catalogs.
     * @return void
     */
    public function testAddedRenamedAndDeletedMappingsAreDetected(): void
    {
        $this->probe();
        $this->writeMapping('Extra', 'extra_items');
        (new Generator($this->configuration))->build();
        unlink((new MappingManifest($this->configuration))->path());
        $added = $this->probe();
        self::assertTrue($added['reader_loaded']);
        self::assertSame(['extra_items' => true, 'items' => true], $added['tables']);
        rename($this->mappingPath('Extra'), $this->configuration->mappingDirectory.'/renamed.dcm.xml');
        $this->assertProbeFailure('Mapping class, namespace, or filename conflicts');
        unlink($this->configuration->mappingDirectory.'/renamed.dcm.xml');
        unlink($this->mappingPath('Item'));
        $this->assertProbeFailure('No Doctrine .dcm.xml mappings found');
    }

    /** Removing one file rebuilds table ownership instead of keeping the previous catalog.
     * @return void
     */
    public function testDeletingOneMappingUpdatesOwnedTables(): void
    {
        $this->writeMapping('Other', 'other_items');
        (new Generator($this->configuration))->build();
        unlink((new MappingManifest($this->configuration))->path());
        self::assertTrue($this->probe()['other_owned']);
        unlink($this->mappingPath('Other'));
        $changed = $this->probe();
        self::assertTrue($changed['reader_loaded']);
        self::assertFalse($changed['other_owned']);
        self::assertFalse($this->probe()['reader_loaded']);
    }

    /** New processes receive updated enum labels in the same original ordinal positions.
     * @return void
     */
    public function testEnumChangesAreRegisteredFromRebuiltSummary(): void
    {
        $this->probe();
        $path = $this->mappingPath('Item');
        file_put_contents($path, str_replace('done', 'sent', file_get_contents($path)));
        $changed = $this->probe();
        self::assertTrue($changed['reader_loaded']);
        self::assertSame([['new', 'sent'], 1], array_values($changed['enums'])[0]);
        self::assertSame($changed['enums'], $this->probe()['enums']);
    }

    /** A previously warm project still reports XSD and semantic errors and never caches failures.
     * @return void
     */
    public function testInvalidMappingsRemainVisibleOnEveryRequest(): void
    {
        $this->probe();
        $path = $this->mappingPath('Item');
        $valid = file_get_contents($path);
        file_put_contents($path, str_replace('<entity ', '<entity unknown="bad" ', $valid));
        $this->assertProbeFailure('Invalid Doctrine XML');
        $this->assertProbeFailure('Invalid Doctrine XML');
        file_put_contents($path, str_replace('repository-class="', 'repository-class="Wrong', $valid));
        $this->assertProbeFailure('Set repository-class=');
        file_put_contents($path, '<broken');
        $this->assertProbeFailure('Invalid XML');
        file_put_contents($path, $valid);
        self::assertFalse($this->probe()['reader_loaded']);
    }

    /** PHP's numeric map-key coercion must not change a valid DBAL type name on a warm request.
     * @return void
     */
    public function testNumericEnumTypeNamesRemainStringsAtRegistration(): void
    {
        $path = $this->mappingPath('Item');
        $type = 'enum_'.str_replace('\\', '_', $this->configuration->namespace).'_Item';
        file_put_contents($path, str_replace('type="'.$type.'"', 'type="42"', file_get_contents($path)));
        $cold = $this->probe();
        $warm = $this->probe();
        self::assertTrue($cold['reader_loaded']);
        self::assertFalse($warm['reader_loaded']);
        self::assertSame([['new', 'done'], 1], $warm['enums'][42]);
    }

    /** Invalid enum declarations fail at registration and cannot become a successful cached summary.
     * @return void
     */
    public function testInvalidEnumsAreNotCached(): void
    {
        $path = $this->mappingPath('Item');
        file_put_contents($path, str_replace('done', 'new', file_get_contents($path)));
        $this->assertProbeFailure('Enum labels must be');
        self::assertSame([], glob($this->configuration->temporaryDirectory.'/commonorm-cache/commonorm_runtime/*/*/*'));
    }

    /** Same root/namespace with a different mapping directory cannot reuse the first table catalog.
     * @return void
     */
    public function testMappingDirectoryAndProjectRootIsolation(): void
    {
        $this->probe();
        mkdir($this->configuration->root.'/alternate');
        $xml = str_replace('table="items"', 'table="other_items"', file_get_contents($this->mappingPath('Item')));
        file_put_contents($this->configuration->root.'/alternate/'.basename($this->mappingPath('Item')), $xml);
        $alternate = $this->probe(mappingDirectory: 'alternate');
        self::assertTrue($alternate['reader_loaded']);
        self::assertSame(['other_items' => true], $alternate['tables']);
        self::assertFalse($this->probe(mappingDirectory: 'alternate')['reader_loaded']);
        self::assertSame(['items' => true], $this->probe()['tables']);
        mkdir($this->configuration->root.'/second/schema', 0775, true);
        file_put_contents($this->configuration->root.'/second/schema/'.basename($this->mappingPath('Item')), $xml);
        $second = new Configuration($this->configuration->root.'/second', $this->configuration->namespace,
            temporaryDirectory: $this->configuration->temporaryDirectory);
        (new Generator($second))->build();
        unlink((new MappingManifest($second))->path());
        self::assertTrue($this->probe(root: $second->root)['reader_loaded']);
        self::assertFalse($this->probe(root: $second->root)['reader_loaded']);
    }

    /** Broken files and structurally invalid payloads rebuild through the existing validation boundary.
     * @return void
     */
    public function testIncompleteAndInvalidCacheEntriesAreRebuilt(): void
    {
        $this->probe();
        $paths = glob($this->configuration->temporaryDirectory.'/commonorm-cache/commonorm_runtime/*/*/*');
        self::assertCount(1, $paths);
        $contents = file_get_contents($paths[0]);
        file_put_contents($paths[0], 'incomplete');
        self::assertTrue($this->probe()['reader_loaded']);
        $key = rawurldecode(explode("\n", $contents)[1]);
        file_put_contents($paths[0], '0'."\n".rawurlencode($key)."\n".'a:broken');
        self::assertTrue($this->probe()['reader_loaded']);
        $cache = new FilesystemAdapter('commonorm_runtime', 0, $this->configuration->temporaryDirectory.'/commonorm-cache');
        $cache->save($cache->getItem($key)->set(['fingerprint' => $key, 'enums' => [], 'tables' => [42]]));
        self::assertTrue($this->probe()['reader_loaded']);
        self::assertFalse($this->probe()['reader_loaded']);
    }

    /** A failed summary write affects performance only; the request still validates and initializes.
     * @return void
     */
    public function testUnavailableSummaryStorageFallsBackToValidatedRead(): void
    {
        mkdir($this->configuration->temporaryDirectory.'/commonorm-cache', 0775, true);
        file_put_contents($this->configuration->temporaryDirectory.'/commonorm-cache/commonorm_runtime', 'blocked directory');
        self::assertTrue($this->probe()['reader_loaded']);
        self::assertTrue($this->probe()['reader_loaded']);
    }

    /** A warm cache still honors DBAL's process-wide enum conflict boundary.
     * @return void
     */
    public function testWarmEnumRegistrationRejectsConflicts(): void
    {
        $this->probe();
        $command = [...$this->command(), '', 'conflict'];
        $this->assertProbeFailure('Conflicting enum registration', $command);
    }

    /** A changed namespace cannot reuse data cached for the same root and XML files.
     * @return void
     */
    public function testNamespaceIsolation(): void
    {
        $this->probe();
        $command = [...$this->command(), '', 'factory'];
        $command[6] .= 'Other';
        $this->assertProbeFailure('Mapping class, namespace, or filename conflicts', $command);
        self::assertFalse($this->probe()['reader_loaded']);
    }

    /** Development and test environments validate on every request, regardless of production entries.
     * @return void
     */
    public function testDevelopmentAndTestBypassPersistentSummary(): void
    {
        $this->probe();
        foreach (['dev', 'test'] as $environment) {
            self::assertTrue($this->probe(environment: $environment)['reader_loaded']);
            self::assertTrue($this->probe(environment: $environment)['xml_loaded']);
        }
        self::assertFalse($this->probe()['reader_loaded']);
    }

    /** Concurrent first requests publish complete interchangeable data through Symfony's atomic writes.
     * @return void
     */
    public function testConcurrentColdRequestsProduceReusableSummary(): void
    {
        $processes = [];
        $outputs = [];
        for ($index = 0; $index < 4; $index++) {
            $output = $this->configuration->root.'/concurrent-'.$index.'.json';
            $outputs[] = $output;
            $processes[] = proc_open($this->command(), [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output.'.err', 'w']], $pipes);
        }
        foreach ($processes as $index => $process) {
            self::assertSame(0, proc_close($process), file_get_contents($outputs[$index].'.err'));
            $result = json_decode(file_get_contents($outputs[$index]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['items' => true], $result['tables']);
        }
        self::assertFalse($this->probe()['reader_loaded']);
    }

    /** Write one conventional mapping with an ordinal enum and a field used to test metadata invalidation.
     * @param string $name Model short name.
     * @param string $table Owned physical table.
     * @return void
     */
    private function writeMapping(string $name, string $table): void
    {
        $namespace = $this->configuration->namespace;
        $type = 'enum_'.str_replace('\\', '_', $namespace).'_'.$name;
        file_put_contents($this->mappingPath($name), '<?xml version="1.0"?><doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">'
            .'<entity name="'.$namespace.'\\entities\\'.$name.'" table="'.$table.'" repository-class="'.$namespace.'\\repositories\\'.$name.'Repository">'
            .'<id name="id" type="integer"><generator strategy="AUTO"/></id><field name="name" type="string" length="80" nullable="true"/>'
            .'<field name="status" type="'.$type.'"><options><option name="commonormEnumValues"><option name="0">new</option><option name="1">done</option></option></options></field>'
            .'</entity></doctrine-mapping>');
    }

    /** Resolve the mapping convention without loading a reader in the child process.
     * @param string $name Model short name.
     * @return string Absolute fixture path.
     */
    private function mappingPath(string $name): string
    {
        return $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml';
    }

    /** Build shell-free subprocess arguments; the shared cache is explicit and outside individual roots.
     * @param string $mappingDirectory Relative mapping directory.
     * @param string $environment Requested cache mode.
     * @param string|null $root Optional second project root.
     * @return list<string> PHP command and probe arguments.
     */
    private function command(string $mappingDirectory = 'schema', string $environment = 'prod', ?string $root = null): array
    {
        return [PHP_BINARY, '-d', 'opcache.enable_cli=0', __DIR__.'/Fixtures/runtime-cache/probe.php',
            dirname(__DIR__).'/vendor/autoload.php', $root ?? $this->configuration->root,
            $this->configuration->namespace, $mappingDirectory, $this->configuration->temporaryDirectory, $environment, 'metadata'];
    }

    /** Execute one ordinary request in a fresh process, sharing no PHP state with previous requests.
     * @param string $mappingDirectory Relative mapping directory.
     * @param string $environment Requested cache mode.
     * @param string|null $root Optional second project root.
     * @return array<string, mixed> Probe serialization payload.
     */
    private function probe(string $mappingDirectory = 'schema', string $environment = 'prod', ?string $root = null): array
    {
        $process = proc_open($this->command($mappingDirectory, $environment, $root), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        self::assertSame('', $error);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Verify failures retain useful mapping errors rather than returning a cached successful manager.
     * @param string $message Expected validation message fragment.
     * @param list<string>|null $command Optional alternate probe arguments.
     * @return void
     */
    private function assertProbeFailure(string $message, ?array $command = null): void
    {
        $process = proc_open($command ?? $this->command(), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(1, proc_close($process));
        self::assertSame('', $output);
        self::assertStringContainsString($message, $error);
    }
}
