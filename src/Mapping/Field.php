<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Mapping;

use InvalidArgumentException;

/** Immutable description of one scalar column, including its original enum storage and defaults. */
class Field
{
    public readonly string $name;
    public readonly string $column;
    public readonly string $type;
    public readonly bool $nullable;
    public readonly bool $identifier;
    public readonly bool $generated;
    public readonly ?int $length;
    /** @var array<string, mixed> Doctrine mapping options retained at its metadata boundary. */
    public readonly array $options;

    /** Capture the column definition used by generation and schema tooling.
     * @param string $name PHP property name.
     * @param string $column Database column name.
     * @param string $type Registered DBAL type.
     * @param bool $nullable Whether SQL NULL is permitted.
     * @param bool $identifier Whether this column participates in the primary key.
     * @param bool $generated Whether the database assigns its value.
     * @param int|null $length Declared string length.
     * @param array<string, mixed> $options Doctrine field options, including ordered enum values.
     * @return void
     * @throws InvalidArgumentException If a PHP property name is invalid.
     */
    public function __construct(string $name, string $column, string $type, bool $nullable = false, bool $identifier = false, bool $generated = false, ?int $length = null, array $options = [])
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
            throw new InvalidArgumentException('Invalid mapped property '.$name.'.');
        }
        $this->name = $name;
        $this->column = $column;
        $this->type = $type;
        $this->nullable = $nullable;
        $this->identifier = $identifier;
        $this->generated = $generated;
        $this->length = $length;
        $this->options = $options;
    }

    /** Resolve the public PHP scalar type while retaining large unsigned BIGINT values as strings.
     * @return string PHP declaration suitable for a generated property or parameter.
     * @throws InvalidArgumentException If this generator has no scalar contract for the DBAL type.
     */
    public function phpType(): string
    {
        if ($this->labels() !== []) {
            return 'string';
        }
        return match ($this->type) {
            'integer', 'smallint', 'commonorm_tinyint' => 'int',
            'bigint' => 'int|string',
            'float', 'smallfloat' => 'float',
            'boolean' => 'bool',
            'string', 'text', 'ascii_string', 'guid', 'decimal' => 'string',
            'datetime_immutable', 'datetimetz_immutable', 'date_immutable', 'time_immutable', 'commonorm_timestamp' => '\\DateTimeImmutable',
            'json', 'simple_array' => 'array',
            default => throw new InvalidArgumentException('Unsupported generated PHP type for '.$this->type.'.'),
        };
    }

    /** Read enum labels in their original zero-based storage order.
     * @return list<string> Accepted labels, or an empty list for an ordinary column.
     */
    public function labels(): array { return $this->options['commonormEnumValues'] ?? []; }

    /** Construct the constant prefix from the physical column, preserving familiar Propel naming.
     * @return string Uppercase PHP identifier.
     */
    public function constantPrefix(): string { return strtoupper($this->column); }
}
