<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Mapping;

/** One owning, single-column association to a concrete generated entity. */
class Association
{
    public readonly string $name;
    public readonly string $target;
    public readonly string $column;
    public readonly string $referencedColumn;
    public readonly string $scalarName;
    public readonly bool $nullable;
    public readonly bool $identifier;

    /** Keep relationship identity explicit for generated accessors and joins.
     * @param string $name PHP association property.
     * @param string $target Fully qualified concrete entity class.
     * @param string $column Local foreign-key column.
     * @param string $referencedColumn Referenced physical column.
     * @param string $scalarName Public scalar accessor name, for example fileId.
     * @param bool $nullable Whether the association may be absent.
     * @param bool $identifier Whether the association is part of the owner's primary key.
     * @return void
     */
    public function __construct(string $name, string $target, string $column, string $referencedColumn, string $scalarName, bool $nullable, bool $identifier)
    {
        $this->name = $name;
        $this->target = $target;
        $this->column = $column;
        $this->referencedColumn = $referencedColumn;
        $this->scalarName = $scalarName;
        $this->nullable = $nullable;
        $this->identifier = $identifier;
    }
}
