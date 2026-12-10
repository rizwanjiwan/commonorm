<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use Doctrine\ORM\Mapping\Driver\XmlDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Psr\Log\LoggerInterface;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Types\TimestampType;
use rizwanjiwan\commonorm\Types\TinyIntType;
use rizwanjiwan\commonorm\Types\TypeRegistry;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** Creates fresh managers from standard Doctrine XML without generating or altering a database. */
class EntityManagerFactory
{
    /** Increment when runtime summary extraction or validation rules change. */
    private const string RUNTIME_CACHE_VERSION = '1';

    /** Project-owned paths, environment, and connection settings; never written to the cache. */
    protected readonly Configuration $configuration;
    /** Application logger used for initialization and cache diagnostics. */
    private LoggerInterface $log;

    /** Configure the factory using application-owned connection and cache paths.
     * @param Configuration $configuration Project configuration.
     * @return void
     */
    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
        $this->log = $configuration->logger;
    }

    /** Create a manager with PHP 8.5 native lazy objects and environment-appropriate metadata caching.
     * Production reads a generated mapping summary from the release and keeps Doctrine metadata
     * under the shared temporary root. The manifest avoids XML hashing on immutable releases;
     * older projects retain content-hashed summaries in temporary storage. Development/test
     * ignore the manifest, validate mappings directly, and keep metadata in memory.
     * @param Connection|null $connection Explicit caller-owned connection, or configured DBAL connection.
     * @return EntityManager Fresh identity map; bind it to Scope explicitly when using static query access.
     * @throws \Exception If mappings, type registrations, cache, or connection initialization fails.
     */
    public function create(?Connection $connection = null): EntityManager
    {
        $this->registerProjectClasses();
        $information = $this->loadRuntimeMappingInformation();
        foreach ($information->enums as $name => $labels) {
            // PHP coerces numeric string map keys to integers; DBAL still expects the original name.
            TypeRegistry::registerEnum((string) $name, $labels);
        }
        foreach ([TimestampType::NAME => TimestampType::class, TinyIntType::NAME => TinyIntType::class] as $name => $class) {
            if (!Type::hasType($name)) {
                Type::addType($name, $class);
            }
        }
        $cache = $this->configuration->developmentMode
            ? new ArrayAdapter()
            : new PhpFilesAdapter('commonorm_'.hash('sha256', $this->configuration->root.$information->fingerprint), 0, $this->configuration->temporaryDirectory.'/commonorm-cache');
        $orm = ORMSetup::createXMLMetadataConfig([$this->configuration->mappingDirectory], $this->configuration->developmentMode, cache: $cache);
        $orm->enableNativeLazyObjects(true);
        $connection ??= DriverManager::getConnection($this->configuration->connection);
        $connection->getConfiguration()->setSchemaAssetsFilter(new OwnedTables($information->tableNames));
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
            $platform->registerDoctrineTypeMapping('tinyint', TinyIntType::NAME);
            $platform->registerDoctrineTypeMapping('timestamp', TimestampType::NAME);
        } elseif ($platform instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }
        $this->log->debug('Created a commonorm entity manager using native lazy objects.');
        return new EntityManager($connection, $orm);
    }

    /** Prefer a compatible release manifest, then fall back to the content-checked runtime cache.
     * Manifest freshness is checked by build --check and migration/schema tooling, not live requests.
     * Symfony publishes files by atomic rename. Concurrent misses may repeat validation, but neither
     * readers nor writers share managers or connections. Bad cache values are treated as misses;
     * mapping exceptions remain visible. Cache I/O failures are logged and do not skip validation.
     * @return RuntimeMappingInformation Validated initialization data, independent of request state.
     * @throws InvalidArgumentException If mappings are invalid, unreadable, missing, or change during loading.
     * @throws LogicException If enum declarations conflict within this project.
     */
    private function loadRuntimeMappingInformation(): RuntimeMappingInformation
    {
        if (!$this->configuration->developmentMode) {
            $information = (new MappingManifest($this->configuration))->load();
            if ($information !== null) {
                $this->log->debug('Loaded the generated commonorm mapping manifest.');
                return $information;
            }
        }
        $fingerprint = $this->mappingFingerprint();
        $cache = null;
        $item = null;
        if (!$this->configuration->developmentMode) {
            $cache = new FilesystemAdapter('commonorm_runtime', 0, $this->configuration->temporaryDirectory.'/commonorm-cache');
            $cache->setLogger($this->log);
            // Symfony logs unreadable/malformed entries as misses. Suppress PHP notices from
            // decoding a truncated serialization payload; they are cache failures, not XML errors.
            $item = @$cache->getItem($fingerprint);
            if ($item->isHit()) {
                $information = RuntimeMappingInformation::fromCache($item->get(), $fingerprint);
                if ($information !== null) {
                    $this->log->debug('Reused the commonorm runtime mapping summary.');
                    return $information;
                }
                $this->log->warning('Discarding an invalid commonorm runtime mapping summary.');
            }
        }
        $enums = [];
        $tableNames = [];
        foreach ((new MappingReader())->read($this->configuration) as $model) {
            $tableNames[] = $model->table;
            foreach ($model->fields as $field) {
                $labels = $field->labels();
                if ($labels !== []) {
                    // Validate labels and preserve DBAL's existing cross-project conflict checks
                    // before any successful summary is published.
                    TypeRegistry::registerEnum($field->type, $labels);
                    $enums[$field->type] = $labels;
                }
            }
        }
        // Do not publish data under a fingerprint collected before an in-place deployment changed it.
        if ($fingerprint !== $this->mappingFingerprint()) {
            throw new InvalidArgumentException('Doctrine mappings changed during initialization; deploy a complete release and retry the request.');
        }
        $information = new RuntimeMappingInformation($fingerprint, $enums, $tableNames);
        if ($cache !== null && $item !== null && !$cache->save($item->set($information->toCache()))) {
            $this->log->warning('Could not save the commonorm runtime mapping summary; later requests will validate mappings again.');
        }
        $this->log->debug('Validated the commonorm runtime mapping summary.');
        return $information;
    }

    /** Hash the sorted file catalog and bytes without parsing XML or trusting file timestamps.
     * Include project identity, package revisions, and Doctrine's installed XSD. A format-version
     * bump also invalidates summaries after changes to local extraction/validation rules. No result
     * is retained in static state: separate requests and long-running workers discover edits alike.
     * @return string SHA-256 cache key and Doctrine metadata namespace seed.
     * @throws InvalidArgumentException If the catalog or any mapping/schema file cannot be read.
     * @throws \OutOfBoundsException If Composer has no installed metadata for a required package.
     */
    private function mappingFingerprint(): string
    {
        $paths = glob($this->configuration->mappingDirectory.'/*.dcm.xml');
        if ($paths === false || $paths === []) {
            throw new InvalidArgumentException('No Doctrine .dcm.xml mappings found in '.$this->configuration->mappingDirectory.'.');
        }
        sort($paths);
        $driverPath = (new ReflectionClass(XmlDriver::class))->getFileName();
        $paths[] = dirname($driverPath, 4).'/doctrine-mapping.xsd';
        $identity = [self::RUNTIME_CACHE_VERSION, $this->configuration->root,
            $this->configuration->namespace, $this->configuration->mappingDirectory];
        foreach (['rizwanjiwan/commonorm', 'doctrine/orm', 'doctrine/dbal'] as $package) {
            $identity[] = InstalledVersions::getVersion($package);
            $identity[] = InstalledVersions::getReference($package);
        }
        $hashes = [];
        foreach ($paths as $path) {
            $digest = is_file($path) ? @hash_file('sha256', $path) : false;
            if ($digest === false) {
                throw new InvalidArgumentException('Cannot read XML mapping or validation schema: '.$path);
            }
            $hashes[$path] = $digest;
        }
        return hash('sha256', serialize([$identity, $hashes]));
    }

    /** Register generated project classes using Composer's existing loader.
     * @return void
     */
    public function registerProjectClasses(): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->addPsr4($this->configuration->namespace.'\\', $this->configuration->sourceDirectory);
        }
    }
}
