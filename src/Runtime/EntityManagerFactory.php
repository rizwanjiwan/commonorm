<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Composer\Autoload\ClassLoader;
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
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/** Creates fresh managers from standard Doctrine XML without generating or altering a database. */
class EntityManagerFactory
{
    protected readonly Configuration $configuration;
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
     * Production caches use the shared temporary root and a mapping-content namespace. Development
     * and test caches stay in memory. Neither setting introduces another cache implementation.
     * @param Connection|null $connection Explicit caller-owned connection, or configured DBAL connection.
     * @return EntityManager Fresh identity map; bind it to Scope explicitly when using static query access.
     * @throws \Exception If mappings, type registrations, cache, or connection initialization fails.
     */
    public function create(?Connection $connection = null): EntityManager
    {
        $this->registerProjectClasses();
        $models = (new MappingReader())->read($this->configuration);
        $fingerprint = '';
        foreach ($models as $model) {
            $fingerprint .= $model->class.hash_file('sha256', $model->mappingPath);
            foreach ($model->fields as $field) {
                if ($field->labels() !== []) {
                    \rizwanjiwan\commonorm\Types\TypeRegistry::registerEnum($field->type, $field->labels());
                }
            }
        }
        foreach ([TimestampType::NAME => TimestampType::class, TinyIntType::NAME => TinyIntType::class] as $name => $class) {
            if (!Type::hasType($name)) {
                Type::addType($name, $class);
            }
        }
        $cache = $this->configuration->developmentMode
            ? new ArrayAdapter()
            : new PhpFilesAdapter('commonorm_'.hash('sha256', $this->configuration->root.$fingerprint), 0, $this->configuration->temporaryDirectory.'/commonorm-cache');
        $orm = ORMSetup::createXMLMetadataConfig([$this->configuration->mappingDirectory], $this->configuration->developmentMode, cache: $cache);
        $orm->enableNativeLazyObjects(true);
        $connection ??= DriverManager::getConnection($this->configuration->connection);
        $tableNames = [];
        foreach ($models as $model) { $tableNames[] = $model->table; }
        $connection->getConfiguration()->setSchemaAssetsFilter(new OwnedTables($tableNames));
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
