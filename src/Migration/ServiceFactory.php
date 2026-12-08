<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\Migrations\DependencyFactory;

/** Named lazy factories for native migration services, keeping CLI registration free of database access. */
class ServiceFactory
{
    private readonly SchemaProvider $provider;

    /** Retain the shared physical schema provider without loading it.
     * @param SchemaProvider $provider Shared target schema.
     * @return void
     */
    public function __construct(SchemaProvider $provider) { $this->provider = $provider; }

    /** Create the native-compatible diff service on first use.
     * @param DependencyFactory $dependencies Native migration container supplied by Doctrine.
     * @return DiffGenerator Initialized diff generator.
     * @throws \Exception If database services cannot be initialized.
     */
    public function createDiffGenerator(DependencyFactory $dependencies): DiffGenerator
    {
        return new DiffGenerator($dependencies, $this->provider);
    }

    /** Create the native-compatible file generator without allowing migration replacement.
     * @param DependencyFactory $dependencies Native migration container supplied by Doctrine.
     * @return Generator Configured migration file generator.
     * @throws \Exception If migration configuration cannot be loaded.
     */
    public function createMigrationGenerator(DependencyFactory $dependencies): Generator
    {
        return new Generator($dependencies->getConfiguration());
    }
}
