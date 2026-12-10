<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Provider\SchemaProvider as DoctrineSchemaProvider;
use Doctrine\ORM\Tools\SchemaTool;
use LogicException;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Platform\MySqlPlatform;
use rizwanjiwan\commonorm\Platform\PlatformInterface;
use rizwanjiwan\commonorm\Platform\SqlitePlatform;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\MappingManifest;

/** Supplies Doctrine Migrations with the same physical schema used for new database/fixture creation. */
class SchemaProvider implements DoctrineSchemaProvider
{
    private readonly Project $project;
    /** @var list<PlatformInterface> Explicit platform implementations, open to additional database support. */
    private readonly array $platforms;
    /** @var list<string> Notices produced by the most recent schema preparation. */
    private array $notices = [];

    /** Install built-in platforms or application-supplied extensions without a global registry.
     * @param Project $project Lazy consuming-project bootstrap.
     * @param list<PlatformInterface>|null $platforms Explicit implementations, or the MySQL/SQLite defaults.
     * @return void
     */
    public function __construct(Project $project, ?array $platforms = null)
    {
        $this->project = $project;
        $this->platforms = $platforms ?? [new MySqlPlatform(), new SqlitePlatform()];
    }

    /** Check generated mapping freshness and build a target schema without executing any DDL.
     * @return Schema Doctrine DBAL schema suitable for diffing or schema creation.
     * @throws LogicException If the selected database platform has no registered implementation.
     * @throws \Exception If mappings or metadata cannot be loaded.
     */
    public function createSchema(): Schema
    {
        (new MappingManifest($this->project->configuration()))->assertFresh();
        $manager = $this->project->getDefaultManager();
        $schema = (new SchemaTool($manager))->getSchemaFromMetadata($manager->getMetadataFactory()->getAllMetadata());
        foreach ((new MappingReader())->read($this->project->configuration()) as $model) {
            foreach ($model->fields as $field) {
                if ($field->generated) { $schema->getTable($model->table)->getColumn($field->column)->setAutoincrement(true); }
                if ($field->labels() !== []) {
                    // Public labels are strings, but physical defaults are integers. Use the physical
                    // integer type for DDL so DBAL does not quote ordinal defaults as string defaults.
                    $schema->getTable($model->table)->getColumn($field->column)->setType(\Doctrine\DBAL\Types\Type::getType(\rizwanjiwan\commonorm\Types\TinyIntType::NAME));
                }
            }
        }
        $selected = null;
        foreach ($this->platforms as $platform) {
            if ($platform->supports($manager->getConnection()->getDatabasePlatform())) { $selected = $platform; }
        }
        if ($selected === null) { throw new LogicException('No commonorm schema implementation is registered for this database platform.'); }
        $this->notices = $selected->prepareSchema($schema);
        foreach ($this->notices as $notice) { $this->project->configuration()->logger->info($notice); }
        return $schema;
    }

    /** Read reported differences such as SQLite FULLTEXT substitutions.
     * @return list<string> Notices from the most recent createSchema call.
     */
    public function getNotices(): array { return $this->notices; }

    /** Check generated mapping freshness and compare tables while retaining migration history.
     * @return list<string> Platform SQL required to synchronize mapped tables.
     * @throws \Exception If introspection or schema comparison fails.
     */
    public function getUpdateSql(): array
    {
        (new MappingManifest($this->project->configuration()))->assertFresh();
        $connection = $this->project->getDefaultManager()->getConnection();
        $manager = $connection->createSchemaManager();
        $current = $manager->introspectSchema();
        if ($current->hasTable(ConfigurationLoader::VERSION_TABLE)) { $current->dropTable(ConfigurationLoader::VERSION_TABLE); }
        $diff = $manager->createComparator()->compareSchemas($current, $this->createSchema());
        return $connection->getDatabasePlatform()->getAlterSchemaSQL($diff);
    }
}
