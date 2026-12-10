<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

/** Portable mapped-association join types supported by Doctrine's query builder. */
enum JoinType: string
{
    case INNER = 'INNER';
    case LEFT = 'LEFT';
}
