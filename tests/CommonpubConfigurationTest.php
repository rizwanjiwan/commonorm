<?php

declare(strict_types=1);

namespace Tests;

use Monolog\Logger;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\MappingManifest;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Console\Tester\CommandTester;

/** Fresh processes exercise commonpub's real one-time config/logging state without reflection resets. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class CommonpubConfigurationTest extends PackageTestCase
{
    /** Keep each fixture's config mode and logging isolated from the test runner's environment.
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        putenv('CONFIG_ENV');
        putenv('DB_LOG_TABLE=');
    }

    /** Read shared settings, initialize the normal logger, and preserve commonpub's path semantics.
     * @return void
     * @throws \Exception If configuration or logging fails.
     */
    public function testFileConfigurationAndProductionLogging(): void
    {
        $this->writeConfig(['COMMONORM_NAMESPACE' => 'Example\\Database', 'COMMONORM_SOURCE_DIR' => 'models',
            'COMMONORM_MAPPING_DIR' => 'mapping', 'COMMONORM_MIGRATION_DIR' => 'versions', 'COMMONORM_FIXTURE_DIR' => 'seed',
            'DB_DRIVER' => 'pdo_sqlite', 'DB_PATH' => 'data/example.sqlite', 'ENV' => 'dev', 'LOG_LEV' => 'DEBUG',
            'TMP_DIR' => Configuration::commonPath($this->configuration->root.'/custom-tmp')]);
        $project = new Project($this->configuration->root);
        $settings = $project->configuration();
        self::assertSame($settings, $project->configuration());
        self::assertSame('Example\\Database', $settings->namespace);
        self::assertSame($settings->root.'/models', $settings->sourceDirectory);
        self::assertSame($settings->root.'/mapping', $settings->mappingDirectory);
        self::assertSame($settings->root.'/versions', $settings->migrationDirectory);
        self::assertSame($settings->root.'/seed', $settings->fixtureDirectory);
        self::assertSame($settings->root.'/data/example.sqlite', $settings->connection['path']);
        self::assertSame(Config::getTmpDir(), $settings->temporaryDirectory);
        self::assertTrue($settings->developmentMode);
        self::assertInstanceOf(Logger::class, $settings->logger);
        self::assertSame('Commonorm', $settings->logger->getName());
        $settings->logger->debug('Commonpub integration test record.');
        $paths = glob($settings->root.'/logs/commonorm-*.log');
        self::assertCount(1, $paths);
        self::assertStringContainsString('Commonpub integration test record.', file_get_contents($paths[0]));
        self::assertFileDoesNotExist($settings->root.'/data/example.sqlite');
    }

    /** Use the established DB_LOGIN key and retain zero/empty string values without truthy fallbacks.
     * @param string $password Password boundary value.
     * @return void
     * @throws \Exception If configuration fails.
     */
    #[DataProvider('passwords')]
    public function testMysqlConnectionSettingsPreserveCredentials(string $password): void
    {
        $this->writeConfig(['DB_DRIVER' => 'pdo_mysql', 'DB_HOST' => 'database.example.test', 'DB_PORT' => '3307',
            'DB_DATABASE' => 'application', 'DB_LOGIN' => 'existing_staff', 'DB_PASSWORD' => $password]);
        $settings = (new Project($this->configuration->root))->configuration();
        self::assertSame('pdo_mysql', $settings->connection['driver']);
        self::assertSame('database.example.test', $settings->connection['host']);
        self::assertSame(3307, $settings->connection['port']);
        self::assertSame('application', $settings->connection['dbname']);
        self::assertSame('existing_staff', $settings->connection['user']);
        self::assertSame($password, $settings->connection['password']);
    }

    /** SSL paths resolve without opening certificates that exist only on a deployment host.
     * @return void
     * @throws \Exception If shared settings cannot be loaded.
     */
    #[RequiresPhpExtension('pdo_mysql')]
    public function testMysqlSslPathsAndExplicitVerificationRemainLazy(): void
    {
        $this->writeConfig(['DB_DRIVER' => 'pdo_mysql', 'ENV' => 'prod',
            'DB_SSL_CA' => 'storage/mysql-certs/ca-cert.pem', 'DB_SSL_CERT' => '/srv/mysql/client-cert.pem',
            'DB_SSL_KEY' => 'storage/mysql-certs/client-key.pem', 'DB_SSL_VERIFY_SERVER_CERT' => 'false']);
        $settings = (new Project($this->configuration->root))->configuration();
        self::assertSame($settings->root.'/storage/mysql-certs/ca-cert.pem', $settings->connection['driverOptions'][Mysql::ATTR_SSL_CA]);
        self::assertSame('/srv/mysql/client-cert.pem', $settings->connection['driverOptions'][Mysql::ATTR_SSL_CERT]);
        self::assertSame($settings->root.'/storage/mysql-certs/client-key.pem', $settings->connection['driverOptions'][Mysql::ATTR_SSL_KEY]);
        self::assertFalse($settings->connection['driverOptions'][Mysql::ATTR_SSL_VERIFY_SERVER_CERT]);
        self::assertDirectoryDoesNotExist($settings->root.'/storage/mysql-certs');
    }

    /** An explicitly configured CA enables SSL with server verification unless it was disabled.
     * @return void
     * @throws \Exception If shared settings cannot be loaded.
     */
    #[RequiresPhpExtension('pdo_mysql')]
    public function testMysqlSslVerifiesServerByDefault(): void
    {
        $this->writeConfig(['DB_DRIVER' => 'pdo_mysql', 'DB_SSL_CA' => '/deployment-only/ca-cert.pem']);
        $settings = Configuration::fromCommonConfig($this->configuration->root);
        self::assertSame('/deployment-only/ca-cert.pem', $settings->connection['driverOptions'][Mysql::ATTR_SSL_CA]);
        self::assertTrue($settings->connection['driverOptions'][Mysql::ATTR_SSL_VERIFY_SERVER_CERT]);
        self::assertCount(2, $settings->connection['driverOptions']);
    }

    /** Blank certificate paths preserve a normal local connection without extra PDO options.
     * @return void
     * @throws \Exception If shared settings cannot be loaded.
     */
    public function testMysqlWithoutSslPathsKeepsDriverOptionsAbsent(): void
    {
        $this->writeConfig(['DB_DRIVER' => 'pdo_mysql', 'DB_SSL_CA' => '', 'DB_SSL_CERT' => '',
            'DB_SSL_KEY' => '', 'DB_SSL_VERIFY_SERVER_CERT' => 'false']);
        $settings = Configuration::fromCommonConfig($this->configuration->root);
        self::assertArrayNotHasKey('driverOptions', $settings->connection);
    }

    /** Environment-only applications use the same native SSL options as file-based applications.
     * @return void
     * @throws \Exception If environment settings cannot be loaded.
     */
    #[RequiresPhpExtension('pdo_mysql')]
    public function testEnvironmentOnlyMysqlSslSettings(): void
    {
        putenv('CONFIG_ENV=true');
        putenv('DB_DRIVER=pdo_mysql');
        putenv('DB_SSL_CA=/deployment-only/ca.pem');
        putenv('DB_SSL_CERT=/deployment-only/client.pem');
        putenv('DB_SSL_KEY=/deployment-only/client-key.pem');
        putenv('DB_SSL_VERIFY_SERVER_CERT=false');
        $settings = Configuration::fromCommonConfig($this->configuration->root);
        self::assertSame('/deployment-only/ca.pem', $settings->connection['driverOptions'][Mysql::ATTR_SSL_CA]);
        self::assertSame('/deployment-only/client.pem', $settings->connection['driverOptions'][Mysql::ATTR_SSL_CERT]);
        self::assertSame('/deployment-only/client-key.pem', $settings->connection['driverOptions'][Mysql::ATTR_SSL_KEY]);
        self::assertFalse($settings->connection['driverOptions'][Mysql::ATTR_SSL_VERIFY_SERVER_CERT]);
    }

    /** Project initialization and generation work before deployment-only certificate files exist.
     * @return void
     * @throws \Exception If initialization or model generation fails.
     */
    #[RequiresPhpExtension('pdo_mysql')]
    public function testInitAndBuildDoNotOpenSslCertificates(): void
    {
        $this->writeConfig(['DB_DRIVER' => 'pdo_mysql', 'DB_SSL_CA' => 'certs/ca.pem',
            'DB_SSL_CERT' => 'certs/client.pem', 'DB_SSL_KEY' => 'certs/client-key.pem']);
        $this->initialize();
        $application = Application::create($this->configuration->root);
        $model = new CommandTester($application->find('model:create'));
        self::assertSame(0, $model->execute(['name' => 'Widget'], ['interactive' => false]));
        $build = new CommandTester($application->find('build'));
        self::assertSame(0, $build->execute([], ['interactive' => false]));
        self::assertSame(0, $build->execute(['--check' => true], ['interactive' => false]));
        self::assertDirectoryDoesNotExist($this->configuration->root.'/certs');
    }

    /** Passwords remain strings, including values PHP normally treats as false.
     * @return iterable<string, array{string}> Password boundary cases.
     */
    public static function passwords(): iterable
    {
        yield 'empty password' => [''];
        yield 'zero password' => ['0'];
        yield 'embedded equals sign' => ['test=value=kept'];
    }

    /** Existing commonpub applications retain their declared database when they predate DB_DRIVER.
     * @return void
     * @throws \Exception If configuration fails.
     */
    public function testExistingMysqlConfigurationNeedsNoSecondConfigurationFile(): void
    {
        $this->writeConfig(['DB_DATABASE' => 'existing', 'DB_LOGIN' => 'staff', 'DB_HOST' => 'existing.example.test']);
        $settings = Configuration::fromCommonConfig($this->configuration->root);
        self::assertSame('pdo_mysql', $settings->connection['driver']);
        self::assertSame('existing', $settings->connection['dbname']);
        self::assertFileDoesNotExist($settings->root.'/commonorm.php');
    }

    /** commonpub alone owns file/environment precedence and its explicit environment-only mode.
     * @return void
     * @throws \Exception If environment configuration fails.
     */
    public function testEnvironmentOnlyModeWithoutConfigFile(): void
    {
        putenv('CONFIG_ENV=true');
        putenv('COMMONORM_NAMESPACE=Environment\\Database');
        putenv('DB_DRIVER=pdo_sqlite');
        putenv('DB_PATH=:memory:');
        putenv('ENV=prod');
        putenv('LOG_LEV=INFO');
        putenv('LOG_FILE='.Configuration::commonPath($this->configuration->root.'/logs/environment.log'));
        putenv('TMP_DIR='.Configuration::commonPath($this->configuration->root.'/environment-tmp'));
        $settings = (new Project($this->configuration->root))->configuration();
        self::assertSame('Environment\\Database', $settings->namespace);
        self::assertSame(':memory:', $settings->connection['path']);
        self::assertFalse($settings->developmentMode);
        self::assertSame(Config::getTmpDir(), $settings->temporaryDirectory);
        self::assertFileDoesNotExist($settings->root.'/config');
    }

    /** Environment-only initialization creates directories without introducing a higher-priority file.
     * @return void
     * @throws \Exception If initialization fails.
     */
    public function testInitHonorsEnvironmentOnlyConfiguration(): void
    {
        putenv('CONFIG_ENV=true');
        putenv('COMMONORM_NAMESPACE=Environment\\Database');
        putenv('COMMONORM_SOURCE_DIR=environment-models');
        putenv('COMMONORM_MAPPING_DIR=environment-schema');
        putenv('DB_DRIVER=pdo_sqlite');
        putenv('DB_PATH=:memory:');
        putenv('TMP_DIR='.Configuration::commonPath($this->configuration->root.'/environment-tmp'));
        $this->initialize();
        self::assertFileDoesNotExist($this->configuration->root.'/config');
        self::assertFileExists($this->configuration->root.'/config.example');
        self::assertDirectoryExists($this->configuration->root.'/environment-models');
        self::assertDirectoryExists($this->configuration->root.'/environment-schema');
        self::assertDirectoryExists($this->configuration->root.'/environment-tmp');
        self::assertSame('Environment\\Database', Config::get('COMMONORM_NAMESPACE'));
    }

    /** Listing commands and reading migration help must not initialize missing shared settings.
     * @return void
     * @throws \Exception If lazy registration fails.
     */
    public function testListAndHelpWorkBeforeConfigurationExists(): void
    {
        $application = Application::create($this->configuration->root);
        $list = new CommandTester($application->find('list'));
        self::assertSame(0, $list->execute([], ['interactive' => false]));
        self::assertStringContainsString('migrations:diff', $list->getDisplay());
        $help = new CommandTester($application->find('help'));
        self::assertSame(0, $help->execute(['command_name' => 'migrations:migrate'], ['interactive' => false]));
        self::assertStringContainsString('--dry-run', $help->getDisplay());
        self::assertFileDoesNotExist($this->configuration->root.'/config');
        self::assertDirectoryDoesNotExist($this->configuration->root.'/logs');
    }

    /** A present file remains authoritative even when CONFIG_ENV=true is set.
     * @return void
     * @throws \Exception If configuration fails.
     */
    public function testConfigurationFileKeepsCommonpubPrecedence(): void
    {
        putenv('CONFIG_ENV=true');
        putenv('COMMONORM_NAMESPACE=Environment\\Ignored');
        $this->writeConfig(['COMMONORM_NAMESPACE' => 'File\\Selected', 'DB_DRIVER' => 'pdo_sqlite']);
        self::assertSame('File\\Selected', Configuration::fromCommonConfig($this->configuration->root)->namespace);
    }

    /** An application that already initialized commonpub keeps its values when commonorm is embedded.
     * @return void
     * @throws \Exception If shared initialization fails.
     */
    public function testAlreadyInitializedApplicationConfigurationIsRespected(): void
    {
        $path = $this->configuration->root.'/application-config';
        file_put_contents($path, "COMMONORM_NAMESPACE=Application\\Owned\nDB_DRIVER=pdo_sqlite\nDB_PATH=:memory:\n");
        Config::init(Configuration::commonPath($path));
        $this->writeConfig(['COMMONORM_NAMESPACE' => 'Local\\Ignored']);
        $settings = Configuration::fromCommonConfig($this->configuration->root);
        self::assertSame('Application\\Owned', $settings->namespace);
        self::assertSame(':memory:', $settings->connection['path']);
        self::assertSame('Application\\Owned', Config::get('COMMONORM_NAMESPACE'));
    }

    /** Completion appends absent keys once, preserves all existing bytes, and performs no DB logging.
     * @return void
     * @throws \Exception If initialization fails.
     */
    public function testInitPreservesExistingValuesAndIsIdempotent(): void
    {
        $this->writeConfig(['COMMONORM_NAMESPACE' => 'Existing\\Database', 'COMMONORM_SOURCE_DIR' => 'custom-models',
            'COMMONORM_MAPPING_DIR' => 'custom-schema', 'DB_DATABASE' => 'existing_db', 'DB_LOGIN' => 'existing_user',
            'DB_PASSWORD' => 'preserved=value', 'DB_LOG_TABLE' => 'logs', 'DB_LOG_HOST' => 'unavailable.example.test',
            'DB_LOG_PORT' => '1', 'OTHER_APPLICATION_SETTING' => 'retained']);
        $path = $this->configuration->root.'/config';
        $original = file_get_contents($path);
        $this->initialize(['--namespace' => 'New\\Ignored']);
        $completed = file_get_contents($path);
        self::assertStringStartsWith($original, $completed);
        self::assertStringContainsString("DB_DRIVER=pdo_mysql\n", $completed);
        self::assertStringContainsString('preserved=value', $completed);
        self::assertDirectoryExists($this->configuration->root.'/custom-models');
        self::assertDirectoryExists($this->configuration->root.'/custom-schema');
        self::assertCount(0, glob($this->configuration->root.'/logs/*.log'));
        $this->initialize();
        self::assertSame($completed, file_get_contents($path));
    }

    /** A fresh initializer creates a flat config and schema directory without initializing runtime state.
     * @return void
     * @throws \Exception If initialization or generation fails.
     */
    public function testFreshInitBuildAndRealRepositoryUseSharedConfiguration(): void
    {
        $this->initialize();
        self::assertFileExists($this->configuration->root.'/config');
        self::assertFileExists($this->configuration->root.'/config.example');
        self::assertDirectoryExists($this->configuration->root.'/schema');
        self::assertFileDoesNotExist($this->configuration->root.'/commonorm.php');
        $project = new Project($this->configuration->root);
        $application = Application::create($this->configuration->root, $project);
        $model = new CommandTester($application->find('model:create'));
        self::assertSame(0, $model->execute(['name' => 'Document'], ['interactive' => false]));
        $build = new CommandTester($application->find('build'));
        self::assertSame(0, $build->execute([], ['interactive' => false]));
        self::assertFileDoesNotExist($this->configuration->root.'/var/database.sqlite');
        $schema = new CommandTester($application->find('orm:schema-tool:create'));
        self::assertSame(0, $schema->execute([], ['interactive' => false]));
        $class = $this->generated('entities\\Document');
        $document = new $class();
        $class::getRepository($project->getDefaultManager())->save($document);
        self::assertGreaterThan(0, $document->getId());
        self::assertSame(1, $class::getRepository()->query()->count());
        self::assertInstanceOf(ArrayAdapter::class, $project->getDefaultManager()->getConfiguration()->getMetadataCache());
        self::assertCount(1, glob($this->configuration->root.'/logs/commonorm-*.log'));
    }

    /** Legacy projects without a manifest invalidate shared TMP_DIR metadata when XML changes.
     * @return void
     * @throws \Exception If production cache setup or metadata loading fails.
     */
    public function testProductionMetadataCacheUsesSharedTempDirectoryAndMappingFingerprint(): void
    {
        $this->writeConfig(['COMMONORM_NAMESPACE' => $this->configuration->namespace,
            'ENV' => 'prod', 'DB_DRIVER' => 'pdo_sqlite', 'DB_PATH' => ':memory:',
            'TMP_DIR' => Configuration::commonPath($this->configuration->root.'/shared-temp')]);
        $project = new Project($this->configuration->root);
        $model = new CommandTester(Application::create($this->configuration->root, $project)->find('model:create'));
        $model->execute(['name' => 'Document'], ['interactive' => false]);
        $path = glob($project->configuration()->mappingDirectory.'/*.dcm.xml')[0];
        file_put_contents($path, str_replace('</entity>', '<field name="name" type="string" length="80" nullable="true"/></entity>', file_get_contents($path)));
        (new Generator($project->configuration()))->build();
        // Model a pre-manifest release; immutable-release behavior has its own deployment tests.
        unlink((new MappingManifest($project->configuration()))->path());
        $manager = $project->getDefaultManager();
        $class = $this->generated('entities\\Document');
        self::assertSame(80, $manager->getClassMetadata($class)->getFieldMapping('name')->length);
        self::assertInstanceOf(PhpFilesAdapter::class, $manager->getConfiguration()->getMetadataCache());
        self::assertDirectoryExists($this->configuration->root.'/shared-temp/commonorm-cache');
        file_put_contents($path, str_replace('length="80"', 'length="120"', file_get_contents($path)));
        $fresh = $project->createManager($manager->getConnection());
        self::assertSame(120, $fresh->getClassMetadata($class)->getFieldMapping('name')->length);
    }

    /** An old config/doctrine directory must never be overwritten with the new shared config file.
     * @return void
     */
    public function testInitRejectsConfigurationDirectoryCollision(): void
    {
        mkdir($this->configuration->root.'/config/doctrine', 0775, true);
        file_put_contents($this->configuration->root.'/config/doctrine/retained.xml', 'retained mapping');
        try {
            $this->initialize();
            self::fail('An existing config directory must block creation of a config file.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('config is a directory', $exception->getMessage());
        }
        self::assertSame('retained mapping', file_get_contents($this->configuration->root.'/config/doctrine/retained.xml'));
    }

    /** Missing config is reported by commonpub unless environment-only mode was explicitly enabled.
     * @return void
     */
    public function testMissingConfigurationUsesCommonpubFailureBoundary(): void
    {
        $this->expectException(\rizwanjiwan\common\classes\exceptions\FileNotExistException::class);
        (new Project($this->configuration->root))->configuration();
    }

    /** Invalid values are rejected while creating the existing typed configuration snapshot.
     * @param array<string, string> $values Invalid configuration payload.
     * @return void
     */
    #[DataProvider('invalidSettings')]
    public function testInvalidSharedSettingsAreRejected(array $values): void
    {
        $this->writeConfig($values);
        $this->expectException(\InvalidArgumentException::class);
        Configuration::fromCommonConfig($this->configuration->root);
    }

    /** Keep invalid-input expectations independent from the loader's implementation.
     * @return iterable<string, array{array<string, string>}> Validation cases.
     */
    public static function invalidSettings(): iterable
    {
        yield 'unknown driver' => [['DB_DRIVER' => 'unknown']];
        yield 'nonnumeric port' => [['DB_DRIVER' => 'pdo_mysql', 'DB_PORT' => 'not-a-port']];
        yield 'zero port' => [['DB_DRIVER' => 'pdo_mysql', 'DB_PORT' => '0']];
        yield 'oversized port' => [['DB_DRIVER' => 'pdo_mysql', 'DB_PORT' => '65536']];
        yield 'invalid SSL verification' => [['DB_DRIVER' => 'pdo_mysql', 'DB_SSL_VERIFY_SERVER_CERT' => 'yes']];
        yield 'invalid namespace' => [['COMMONORM_NAMESPACE' => 'Invalid Namespace']];
        yield 'output traversal' => [['COMMONORM_MAPPING_DIR' => '../outside']];
    }

    /** Write a native commonpub configuration fixture; values use its documented literal syntax.
     * @param array<string, string> $values Shared configuration map.
     * @return void
     */
    private function writeConfig(array $values): void
    {
        $contents = "# Isolated commonpub configuration fixture.\n";
        foreach ($values as $key => $value) { $contents .= $key.'='.$value."\n"; }
        file_put_contents($this->configuration->root.'/config', $contents);
    }

    /** Invoke the actual initializer before commonpub is otherwise configured.
     * @param array<string, string> $options Optional Symfony argument overrides.
     * @return CommandTester Completed initializer.
     * @throws \Exception If initialization fails.
     */
    private function initialize(array $options = []): CommandTester
    {
        $arguments = ['--namespace' => $this->configuration->namespace];
        foreach ($options as $key => $value) { $arguments[$key] = $value; }
        $tester = new CommandTester(Application::create($this->configuration->root)->find('init'));
        self::assertSame(0, $tester->execute($arguments, ['interactive' => false]), $tester->getDisplay());
        return $tester;
    }
}
