<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Mapping;

/** One generation unit read from a standard Doctrine XML entity mapping. */
class Model
{
    public readonly string $class;
    public readonly string $table;
    /** @var list<Field> Declared scalar columns. */
    public readonly array $fields;
    /** @var list<Association> Owning relationships. */
    public readonly array $associations;
    public readonly string $mappingPath;

    /** Preserve source ownership and typed members across parser/generator boundaries.
     * @param string $class Fully qualified concrete entity class.
     * @param string $table Physical table name.
     * @param list<Field> $fields Scalar definitions in mapping order.
     * @param list<Association> $associations Relationship definitions in mapping order.
     * @param string $mappingPath Authoritative Doctrine XML file.
     * @return void
     */
    public function __construct(string $class, string $table, array $fields, array $associations, string $mappingPath)
    {
        $this->class = $class;
        $this->table = $table;
        $this->fields = $fields;
        $this->associations = $associations;
        $this->mappingPath = $mappingPath;
    }

    /** Read the model's short PHP name.
     * @return string Final namespace component.
     */
    public function shortName(): string { return substr($this->class, strrpos($this->class, '\\') + 1); }

    /** Find a physical column required by a relationship.
     * @param string $column Physical column name.
     * @return Field Matching scalar definition.
     * @throws \InvalidArgumentException If the referenced column is not scalar or is missing.
     */
    public function fieldByColumn(string $column): Field
    {
        $found = null;
        foreach ($this->fields as $field) {
            if ($field->column === $column) {
                $found = $field;
            }
        }
        return $found ?? throw new \InvalidArgumentException('Missing scalar column '.$this->table.'.'.$column.'.');
    }
}
