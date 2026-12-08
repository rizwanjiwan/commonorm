<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Doctrine\Migrations\Configuration\EntityManager\EntityManagerLoader;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Console\EntityManagerProvider;
use Doctrine\DBAL\Connection;
use LogicException;
use rizwanjiwan\commonorm\Configuration;

/** Lazy project bootstrap lets init, import, build, list, and help run before a database exists. */
class Project implements EntityManagerProvider, EntityManagerLoader
{
    private readonly string $root;
    private ?Configuration $configuration;
    private ?EntityManagerInterface $manager = null;

    /** Locate one consuming project without opening its database.
     * @param string $root Absolute project root containing the application's shared config file.
     * @param Configuration|null $configuration Explicit configuration for embedding or tests.
     * @return void
     */
    public function __construct(string $root, ?Configuration $configuration = null)
    {
        $this->root = $root;
        $this->configuration = $configuration;
    }

    /** Read shared commonpub settings only when an operation needs a typed configuration snapshot.
     * @return Configuration Validated application settings; injected snapshots are reused directly.
     * @throws \Exception If commonpub configuration, validation, or logger initialization fails.
     */
    public function configuration(): Configuration
    {
        if ($this->configuration === null) {
            $this->configuration = Configuration::fromCommonConfig($this->root);
        }
        return $this->configuration;
    }

    /** Supply the same manager to Doctrine ORM console commands.
     * @return EntityManagerInterface Lazily initialized project manager.
     * @throws \Exception If manager initialization fails.
     */
    public function getDefaultManager(): EntityManagerInterface { return $this->getEntityManager(); }

    /** Resolve the single explicitly supported manager name.
     * @param string $name Requested manager name.
     * @return EntityManagerInterface Project manager.
     * @throws LogicException If a different manager name is requested.
     * @throws \Exception If manager initialization fails.
     */
    public function getManager(string $name): EntityManagerInterface { return $this->getEntityManager($name); }

    /** Supply Doctrine Migrations with the same manager used by ORM commands.
     * @param string|null $name Null or default for this project.
     * @return EntityManagerInterface Shared manager for this CLI invocation.
     * @throws LogicException If the manager name is unknown or its previous flush closed it.
     * @throws \Exception If mapping, connection, or cache initialization fails.
     */
    public function getEntityManager(?string $name = null): EntityManagerInterface
    {
        if ($name !== null && $name !== 'default') { throw new LogicException('Unknown entity manager '.$name.'.'); }
        if ($this->manager === null) {
            $this->manager = $this->createManager();
            $this->manager->getEventManager()->addEventListener([
                \Doctrine\Migrations\Events::onMigrationsVersionExecuting,
                \Doctrine\Migrations\Events::onMigrationsVersionExecuted,
            ], new \rizwanjiwan\commonorm\Migration\DataMigrationListener($this));
            Scope::useManager($this->manager);
        }
        if (!$this->manager->isOpen()) { throw new LogicException('Discard the closed manager after a failed flush; do not retry the write implicitly.'); }
        return $this->manager;
    }

    /** Create a fresh request/job manager using the project's concrete factory extension.
     * @param Connection|null $connection Caller-owned connection to retain, or null for configured settings.
     * @return EntityManagerInterface Fresh manager with no stale managed models.
     * @throws LogicException If a project factory does not extend the package factory contract.
     * @throws \Exception If configuration or manager creation fails.
     */
    public function createManager(?Connection $connection = null): EntityManagerInterface
    {
        $configuration = $this->configuration();
        $factory = new EntityManagerFactory($configuration);
        $factory->registerProjectClasses();
        $class = $configuration->namespace.'\\EntityManagerFactory';
        if (class_exists($class)) {
            if (!is_a($class, EntityManagerFactory::class, true)) { throw new LogicException('The project EntityManagerFactory must extend commonorm\'s factory.'); }
            $factory = new $class($configuration);
        }
        return $factory->create($connection);
    }
}
