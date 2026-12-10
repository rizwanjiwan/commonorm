<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

/** One explicit SQL purpose for a related scope; only owning relationships support join modes.
 * @internal Generated mode methods select these values without accepting arbitrary SQL strings.
 */
enum RelatedQueryMode: string
{
    case EXISTS = 'EXISTS';
    case NOT_EXISTS = 'NOT EXISTS';
    case INNER_JOIN = 'INNER';
    case LEFT_JOIN = 'LEFT';

    /** Determine whether the scope contributes joined rows rather than an existence predicate.
     * @return bool True for INNER/LEFT joins, false for EXISTS/NOT EXISTS.
     */
    public function isJoin(): bool
    {
        return $this === self::INNER_JOIN || $this === self::LEFT_JOIN;
    }
}
