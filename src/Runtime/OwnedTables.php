<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Doctrine\DBAL\Schema\AbstractAsset;

/** DBAL schema filter protecting unrelated tables and retained Propel migration history from diffs. */
class OwnedTables
{
    /** @var list<string> Mapped table names and Doctrine's migration bookkeeping table. */
    private readonly array $names;

    /** Capture the authoritative table catalog at bootstrap.
     * @param list<string> $names Mapped table names.
     * @return void
     */
    public function __construct(array $names) { $this->names = [...$names, \rizwanjiwan\commonorm\Migration\ConfigurationLoader::VERSION_TABLE]; }

    /** Tell DBAL whether an introspected schema asset is managed by this project.
     * @param string|AbstractAsset $assetName Asset name supplied by DBAL.
     * @return bool Whether schema tooling may manage the asset.
     */
    public function __invoke(string|AbstractAsset $assetName): bool
    {
        $name = $assetName instanceof AbstractAsset ? $assetName->getName() : $assetName;
        return in_array($name, $this->names, true);
    }
}
