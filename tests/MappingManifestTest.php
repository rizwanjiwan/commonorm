<?php

declare(strict_types=1);

namespace Tests;

use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\MappingManifest;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\EntityManagerFactory;
use Symfony\Component\Console\Tester\CommandTester;

/** Exercises generated release artifacts through real builds, fresh processes, and native commands. */
class MappingManifestTest extends PackageTestCase
{
    private MappingManifest $manifest;
    private string $mappingPath;

    /** Build a small independent model with an ordinal enum, without opening any database.
     * @return void
     * @throws \Exception If fixture generation fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->configuration->mappingDirectory);
        $this->mappingPath = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\Item')).'.dcm.xml';
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        $content = '<id name="id" type="integer"/><field name="label" type="string" length="80"/>'
            .'<field name="status" type="enum_'.str_replace('\\', '_', $this->configuration->namespace).'_status">'
            .'<options><option name="commonormEnumValues"><option name="0">new</option><option name="1">done</option></option></options></field>';
        file_put_contents($this->mappingPath, str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'],
            [$this->configuration->namespace, 'Item', 'items', $content], $template));
        $this->manifest = new MappingManifest($this->configuration);
        (new Generator($this->configuration))->build();
    }

    /** A cold manifest skips CommonORM XML work, while Doctrine's standard metadata cache still warms.
     * @return void
     * @throws \Exception If a separate runtime process fails.
     */
    public function testColdAndWarmRequestsPreserveEnumsTablesAndMetadata(): void
    {
        $cold = $this->probe();
        $warm = $this->probe();
        self::assertFalse($cold['reader_loaded']);
        self::assertFalse($cold['xml_loaded']);
        self::assertTrue($cold['doctrine_xml_loaded']);
        self::assertFalse($warm['reader_loaded']);
        self::assertFalse($warm['doctrine_xml_loaded']);
        self::assertSame(['items' => true], $warm['tables']);
        self::assertFalse($warm['unrelated_owned']);
        self::assertTrue($warm['migration_owned']);
        self::assertSame([['new', 'done'], 1], array_values($warm['enums'])[0]);
        self::assertSame($cold['fields'], $warm['fields']);
    }

    /** Generated JSON stays unchanged on a repeat build and includes no host paths or credentials.
     * @return void
     * @throws \Exception If generation or JSON decoding fails.
     */
    public function testBuildAndCheckAreDeterministicAndDoNotRewriteUnchangedFiles(): void
    {
        $path = $this->manifest->path();
        $contents = file_get_contents($path);
        self::assertStringNotContainsString($this->configuration->root, $contents);
        self::assertStringNotContainsString('password', $contents);
        touch($path, 1234567890);
        self::assertSame([], (new Generator($this->configuration))->build(true)->changedPaths);
        self::assertSame([], (new Generator($this->configuration))->build()->changedPaths);
        clearstatcache(true, $path);
        self::assertSame(1234567890, filemtime($path));
        self::assertSame($contents, file_get_contents($path));
        unlink($path);
        $check = (new Generator($this->configuration))->build(true);
        self::assertSame([$path], $check->changedPaths);
        self::assertFileDoesNotExist($path);
        (new Generator($this->configuration))->build();
        self::assertSame($contents, file_get_contents($path));
    }

    /** The same release can move roots and cache directories without changing tracked content.
     * @return void
     * @throws \Exception If copied release initialization fails.
     */
    public function testReleaseCanMoveToAnotherRoot(): void
    {
        $root = $this->configuration->root.'/release';
        mkdir($root);
        $this->copyDirectory($this->configuration->mappingDirectory, $root.'/schema');
        $this->copyDirectory($this->configuration->sourceDirectory, $root.'/src/Database');
        $configuration = new Configuration($root, $this->configuration->namespace);
        $manifest = new MappingManifest($configuration);
        self::assertSame($this->manifest->fingerprint(), $manifest->fingerprint());
        self::assertSame([], (new Generator($configuration))->build(true)->changedPaths);
        $manifest->assertFresh();
        $result = $this->probe($configuration);
        self::assertFalse($result['reader_loaded']);
        self::assertSame(['items' => true], $result['tables']);
    }

    /** Startup does not even require a mapping catalog when a compatible manifest is deployed.
     * Actual metadata misses still require XML through Doctrine's standard driver.
     * @return void
     * @throws \Exception If isolated manager creation fails.
     */
    public function testProductionStartupDoesNotReadMappingsButFreshnessCheckStillDoes(): void
    {
        rename($this->configuration->mappingDirectory, $this->configuration->root.'/hidden-schema');
        $result = $this->probe(metadata: false);
        self::assertFalse($result['reader_loaded']);
        $this->expectException(\InvalidArgumentException::class);
        $this->manifest->assertFresh();
    }

    /** Runtime trusts deployed inputs; explicit checks detect preserved-size/mtime edits and rebuilds.
     * @return void
     * @throws \Exception If generation or verification fails.
     */
    public function testStaleSummaryIsDetectedWithoutBeingRepairedByCheck(): void
    {
        $old = file_get_contents($this->manifest->path());
        $mtime = filemtime($this->mappingPath);
        file_put_contents($this->mappingPath, str_replace('length="80"', 'length="81"', file_get_contents($this->mappingPath)));
        touch($this->mappingPath, $mtime);
        self::assertFalse($this->probe()['reader_loaded']);
        try {
            $this->manifest->assertFresh();
            self::fail('An explicit deployment check must reject modified XML.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('Run commonorm build', $exception->getMessage());
        }
        $check = (new Generator($this->configuration))->build(true);
        self::assertContains($this->manifest->path(), $check->changedPaths);
        self::assertSame($old, file_get_contents($this->manifest->path()));
        (new Generator($this->configuration))->build();
        $this->manifest->assertFresh();
        self::assertNotSame($old, file_get_contents($this->manifest->path()));
        self::assertSame(81, $this->probe()['fields'][$this->generated('entities\\Item').'::label']);
    }

    /** Artifact failures retain full validation as the runtime fallback and block explicit checks.
     * @param string $damage Corruption or compatibility condition to apply to the JSON boundary.
     * @return void
     * @throws \Exception If setup or runtime fallback fails.
     */
    #[DataProvider('damagedArtifacts')]
    public function testDamagedArtifactFallsBackAtRuntimeAndBlocksChecks(string $damage): void
    {
        $payload = json_decode(file_get_contents($this->manifest->path()), true, flags: JSON_THROW_ON_ERROR);
        if ($damage === 'format') { $payload['identity']['format'] = 'unknown'; }
        elseif ($damage === 'dependency') { $payload['identity']['packages']['doctrine/orm'][1] = 'other-release'; }
        elseif ($damage === 'namespace') { $payload['identity']['namespace'] = 'Other\\Database'; }
        elseif ($damage === 'tables') { $payload['summary']['tables'] = [42]; }
        elseif ($damage === 'enum') { $payload['summary']['enums'] = ['bad' => ['duplicate', 'duplicate']]; }
        elseif ($damage === 'summary') { $payload['summary'] = 'incomplete'; }
        elseif ($damage === 'fingerprint') { $payload['summary']['fingerprint'] = 'invalid'; }
        file_put_contents($this->manifest->path(), $damage === 'json' ? '{' : json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($this->probe()['reader_loaded']);
        $this->expectException(LogicException::class);
        $this->manifest->assertFresh();
    }

    /** Enumerate independent malformed payload and compatibility cases.
     * @return iterable<string, array{string}> Artifact failure mode.
     */
    public static function damagedArtifacts(): iterable
    {
        foreach (['json', 'format', 'dependency', 'namespace', 'tables', 'enum', 'summary', 'fingerprint'] as $damage) {
            yield $damage => [$damage];
        }
    }

    /** Dev/test initialization must observe XML edits even when a production manifest exists.
     * @param string $environment Development environment selection.
     * @return void
     * @throws \Exception If direct XML validation fails.
     */
    #[DataProvider('developmentEnvironments')]
    public function testDevelopmentAndTestIgnoreGeneratedSummary(string $environment): void
    {
        file_put_contents($this->mappingPath, str_replace('length="80"', 'length="81"', file_get_contents($this->mappingPath)));
        $result = $this->probe(environment: $environment);
        self::assertTrue($result['reader_loaded']);
        self::assertSame(81, $result['fields'][$this->generated('entities\\Item').'::label']);
    }

    /** Supply both environments that intentionally bypass persistent caches.
     * @return iterable<string, array{string}> Runtime environment.
     */
    public static function developmentEnvironments(): iterable
    {
        yield 'development' => ['dev'];
        yield 'test' => ['test'];
    }

    /** Native migration services reject stale artifacts before opening even an invalid DB path.
     * @param string $command Native command being checked.
     * @return void
     * @throws \Exception If command setup fails unexpectedly.
     */
    #[DataProvider('migrationCommands')]
    public function testMigrationAndSchemaCommandsRejectStaleSummaryBeforeDatabaseAccess(string $command): void
    {
        file_put_contents($this->mappingPath, str_replace('length="80"', 'length="81"', file_get_contents($this->mappingPath)));
        $configuration = new Configuration($this->configuration->root, $this->configuration->namespace,
            ['driver' => 'pdo_sqlite', 'path' => $this->configuration->root.'/missing/database.sqlite']);
        $project = new Project($configuration->root, $configuration);
        $application = Application::create($configuration->root, $project);
        $tester = new CommandTester($application->find($command));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Run commonorm build');
        $tester->execute([], ['interactive' => false]);
    }

    /** Include execution, diff, discovery, and both schema-tool paths in the stale-artifact check.
     * @return iterable<string, array{string}> Command names.
     */
    public static function migrationCommands(): iterable
    {
        foreach (['migrations:migrate', 'migrations:diff', 'migrations:status', 'orm:schema-tool:create', 'orm:schema-tool:update', 'orm:validate-schema'] as $command) {
            yield $command => [$command];
        }
    }

    /** An application-owned manifest destination must fail before generated PHP is replaced.
     * @return void
     * @throws \Exception If setup fails.
     */
    public function testBuildProtectsUnownedManifest(): void
    {
        $base = $this->configuration->sourceDirectory.'/entities/base/ItemBase.php';
        $original = file_get_contents($base);
        file_put_contents($this->manifest->path(), '{"application":"owned"}');
        file_put_contents($this->mappingPath, str_replace('length="80"', 'length="81"', file_get_contents($this->mappingPath)));
        try {
            (new Generator($this->configuration))->build();
            self::fail('Build must protect an unowned manifest.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('unowned', $exception->getMessage());
        }
        self::assertSame($original, file_get_contents($base));
    }

    /** The actual build command reports stale JSON and preserves it until an explicit rebuild.
     * @return void
     * @throws \Exception If command setup or execution fails unexpectedly.
     */
    public function testBuildCommandChecksManifestWithoutWriting(): void
    {
        $tester = new CommandTester(Application::create($this->configuration->root, $this->project)->find('build'));
        self::assertSame(0, $tester->execute(['--check' => true]));
        $original = file_get_contents($this->manifest->path());
        file_put_contents($this->mappingPath, str_replace('table="items"', 'table="other_items"', file_get_contents($this->mappingPath)));
        self::assertSame(1, $tester->execute(['--check' => true]));
        self::assertSame($original, file_get_contents($this->manifest->path()));
        self::assertSame(0, $tester->execute([]));
        self::assertSame(['other_items' => true], $this->probe()['tables']);
    }

    /** Invalid XML must never replace the last complete artifact or any generated entity base.
     * @return void
     * @throws \Exception If fixture setup fails.
     */
    public function testInvalidMappingsLeavePreviousBuildIntact(): void
    {
        $original = file_get_contents($this->manifest->path());
        $basePath = $this->configuration->sourceDirectory.'/entities/base/ItemBase.php';
        $base = file_get_contents($basePath);
        file_put_contents($this->mappingPath, '<invalid');
        try {
            (new Generator($this->configuration))->build();
            self::fail('Invalid XML must fail before publishing generated files.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Invalid XML', $exception->getMessage());
        }
        self::assertSame($original, file_get_contents($this->manifest->path()));
        self::assertSame($base, file_get_contents($basePath));
    }

    /** Production logs distinguish the fast path from an incompatible-artifact fallback.
     * @return void
     * @throws \Exception If isolated manager initialization fails.
     */
    public function testManifestHitAndFallbackAreLoggedThroughConfiguredLogger(): void
    {
        $handler = new TestHandler();
        $configuration = new Configuration($this->configuration->root, $this->configuration->namespace,
            logger: new Logger('manifest-test', [$handler]));
        $factory = new EntityManagerFactory($configuration);
        $factory->create()->close();
        self::assertTrue($handler->hasDebugThatContains('Loaded the generated commonorm mapping manifest.'));
        file_put_contents($this->manifest->path(), '{');
        $factory->create()->close();
        self::assertTrue($handler->hasWarningThatContains('invalid or incompatible commonorm mapping manifest'));
        self::assertTrue($handler->hasDebugThatContains('Validated the commonorm runtime mapping summary.'));
    }

    /** Run the existing shell-free probe in a fresh process with no inherited metadata or types.
     * @param Configuration|null $configuration Alternate copied release, or the fixture project.
     * @param string $environment Runtime environment.
     * @param bool $metadata Whether to request every mapped class after creating the manager.
     * @return array<string, mixed> Probe JSON payload, including runtime timings and observable state.
     * @throws \JsonException If the probe emits invalid JSON.
     */
    private function probe(?Configuration $configuration = null, string $environment = 'prod', bool $metadata = true): array
    {
        $configuration ??= $this->configuration;
        $command = [PHP_BINARY, '-d', 'opcache.enable_cli=0', __DIR__.'/Fixtures/runtime-cache/probe.php',
            dirname(__DIR__).'/vendor/autoload.php', $configuration->root, $configuration->namespace, 'schema',
            $configuration->temporaryDirectory, $environment, $metadata ? 'metadata' : 'none'];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        self::assertSame('', $error);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Copy only fixture release files, leaving runtime caches behind to model deployment to a host.
     * @param string $source Owned source directory.
     * @param string $destination Owned destination under the fixture root.
     * @return void
     */
    private function copyDirectory(string $source, string $destination): void
    {
        mkdir($destination, 0775, true);
        foreach (new \DirectoryIterator($source) as $entry) {
            if (!$entry->isDot()) {
                $target = $destination.'/'.$entry->getFilename();
                if ($entry->isDir()) { $this->copyDirectory($entry->getPathname(), $target); }
                else { copy($entry->getPathname(), $target); }
            }
        }
    }
}
