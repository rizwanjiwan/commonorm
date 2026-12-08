<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Types;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\SmallIntType;

/** Preserve Propel's physical TINYINT enum representation without treating ordinals as booleans. */
class TinyIntType extends SmallIntType
{
    public const string NAME = 'commonorm_tinyint';

    /** Describe signed or unsigned TINYINT storage on MySQL and integer storage elsewhere.
     * @param array<string, mixed> $column Doctrine's column declaration payload.
     * @param AbstractPlatform $platform Selected database platform.
     * @return string Native column declaration.
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform instanceof AbstractMySQLPlatform
            ? 'TINYINT'.(!empty($column['unsigned']) ? ' UNSIGNED' : '')
            : parent::getSQLDeclaration($column, $platform);
    }
}
