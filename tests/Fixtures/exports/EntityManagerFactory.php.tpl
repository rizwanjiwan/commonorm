<?php

declare(strict_types=1);

namespace NAMESPACE;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use RuntimeException;
use Tests\Support\CsvOutputStream;

/** Add SQL and hydration observations through the ordinary concrete project factory extension. */
class EntityManagerFactory extends EntityManagerFactoryBase
{
    /** Create a real independent connection and manager while exposing their lifecycle to the fixture.
     * @param Connection|null $connection Caller-owned connection, or null for a fresh connection.
     * @return EntityManager Open manager using the same mappings as the export's caller.
     * @throws RuntimeException If the test requests a factory failure before any connection is opened.
     * @throws \Exception If DBAL or the package factory cannot initialize this fixture.
     */
    public function create(?Connection $connection = null): EntityManager
    {
        $probe = CsvOutputStream::$probe;
        if ($probe?->failFactory) { throw new RuntimeException('Fixture read manager creation failed.'); }
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware($this->configuration->logger)]);
        $connection ??= DriverManager::getConnection($this->configuration->connection, $dbal);
        $manager = parent::create($connection);
        if ($probe !== null) {
            $probe->manager = $manager;
            $manager->getEventManager()->addEventListener([Events::postLoad], $probe);
        }
        return $manager;
    }
}
