<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

/** Closed comparison operators used by every generated filter method. */
enum Comparison: string
{
    case EQUAL = '=';
    case NOT_EQUAL = '<>';
    case GREATER_THAN = '>';
    case GREATER_EQUAL = '>=';
    case LESS_THAN = '<';
    case LESS_EQUAL = '<=';
    case LIKE = 'LIKE';
    case NOT_LIKE = 'NOT LIKE';
    case IN = 'IN';
    case NOT_IN = 'NOT IN';
    case ISNULL = 'IS NULL';
    case ISNOTNULL = 'IS NOT NULL';
}
