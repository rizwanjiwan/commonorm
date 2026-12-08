<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Platform;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Schema;

/** Keep MySQL table options, named indexes, unsigned columns, and FULLTEXT indexes intact. */
class MySqlPlatform implements PlatformInterface
{
    /** Match MySQL-family platform implementations provided by DBAL.
     * @param AbstractPlatform $platform Selected platform.
     * @return bool Whether the platform belongs to the MySQL family.
     */
    public function supports(AbstractPlatform $platform): bool { return $platform instanceof AbstractMySQLPlatform; }

    /** MySQL requires no portability rewrite of the authoritative schema.
     * @param Schema $schema Doctrine's target schema.
     * @return list<string> No substitutions are made.
     */
    public function prepareSchema(Schema $schema): array { return []; }
}
