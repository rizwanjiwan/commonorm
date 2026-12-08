<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

/** Select pagination boundary behavior explicitly when porting an existing endpoint. */
enum PaginationMode
{
    /** Require positive page numbers; requests beyond the last page return no models. */
    case STRICT;

    /** Preserve Propel boundaries: zero fetches all, large pages clamp, negative pages fetch the first window. */
    case PROPEL;
}
