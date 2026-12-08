<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Platform;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Schema;

/** Platform-specific schema adjustments; future database support plugs into this explicit contract. */
interface PlatformInterface
{
    /** Decide whether this implementation handles Doctrine's selected platform.
     * @param AbstractPlatform $platform Selected DBAL platform.
     * @return bool Whether this implementation applies.
     */
    public function supports(AbstractPlatform $platform): bool;

    /** Apply declared platform differences before schema comparison or creation.
     * @param Schema $schema Doctrine schema being prepared for this platform.
     * @return list<string> Explicit portability notices for the caller.
     */
    public function prepareSchema(Schema $schema): array;
}
