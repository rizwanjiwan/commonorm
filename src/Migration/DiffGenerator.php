<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Generator\DiffGenerator as NativeDiffGenerator;
use Doctrine\Migrations\Provider\EmptySchemaProvider;

/** Retains native Doctrine diff generation while protecting its own version-history table. */
class DiffGenerator extends NativeDiffGenerator
{
    private readonly Connection $connection;

    /** Wire native services only when a diff is actually requested.
     * @param DependencyFactory $dependencies Doctrine's native services.
     * @param SchemaProvider $provider Shared target physical schema.
     * @return void
     * @throws \Exception If database or migration services cannot be initialized.
     */
    public function __construct(DependencyFactory $dependencies, SchemaProvider $provider)
    {
        $this->connection = $dependencies->getConnection();
        $manager = $this->connection->createSchemaManager();
        parent::__construct($this->connection->getConfiguration(), $manager, $provider, $this->connection->getDatabasePlatform(), $dependencies->getMigrationGenerator(), $dependencies->getMigrationSqlGenerator(), new EmptySchemaProvider($manager));
    }

    /** Generate native up/down SQL with a temporary bookkeeping exclusion.
     * @param string $fqcn Native migration class name.
     * @param string|null $filterExpression Optional native table filter.
     * @param bool $formatted Whether Doctrine should format SQL.
     * @param bool|null $nowdocOutput Native SQL output style.
     * @param int $lineLength Native generated line length.
     * @param bool $checkDbPlatform Whether to generate a platform guard.
     * @param bool $fromEmptySchema Whether to generate a complete initial schema.
     * @return string Generated migration file path.
     * @throws \Exception If schema comparison or file generation fails.
     */
    public function generate(string $fqcn, ?string $filterExpression, bool $formatted = false, ?bool $nowdocOutput = null, int $lineLength = 120, bool $checkDbPlatform = true, bool $fromEmptySchema = false): string
    {
        $configuration = $this->connection->getConfiguration();
        $original = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(new SchemaFilter($original, $filterExpression));
        try {
            return parent::generate($fqcn, null, $formatted, $nowdocOutput, $lineLength, $checkDbPlatform, $fromEmptySchema);
        } finally {
            $configuration->setSchemaAssetsFilter($original);
        }
    }
}
