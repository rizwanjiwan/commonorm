<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

/** Explicit ordering accepted by generated orderBy methods. */
enum SortDirection: string
{
    case ASC = 'ASC';
    case DESC = 'DESC';
}
