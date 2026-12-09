<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Types;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;

/** Immutable values explicitly mapped to physical MySQL TIMESTAMP, with SQLite microsecond precision.
 * A logical Propel TIMESTAMP alone does not establish the physical type of an existing column.
 */
class TimestampType extends DateTimeImmutableType
{
    public const string NAME = 'commonorm_timestamp';

    /** Preserve TIMESTAMP instead of silently changing an existing MySQL column to DATETIME.
     * @param array<string, mixed> $column DBAL column declaration.
     * @param AbstractPlatform $platform Database platform.
     * @return string Native timestamp declaration.
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform instanceof AbstractMySQLPlatform ? 'TIMESTAMP' : parent::getSQLDeclaration($column, $platform);
    }

    /** Bind immutable timestamps without discarding SQLite precision.
     * @param mixed $value Immutable timestamp or null.
     * @param AbstractPlatform $platform Database platform.
     * @return string|null Database timestamp representation.
     * @throws \Doctrine\DBAL\Types\Exception\InvalidType If the value is not an immutable date.
     */
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        return $value instanceof DateTimeImmutable && $platform instanceof SQLitePlatform
            ? $value->format('Y-m-d H:i:s.u')
            : parent::convertToDatabaseValue($value, $platform);
    }
}
