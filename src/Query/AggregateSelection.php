<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Query;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use UnexpectedValueException;

/** One selected SQL expression and its public result contract, shared by report validation and conversion.
 * @internal Generated aggregate methods create these records; applications supply DTOs instead.
 */
final readonly class AggregateSelection
{
    public string $expression;
    public string $alias;
    public string $type;
    public string $phpType;
    public bool $nullable;
    public bool $emptyIsNull;

    /** Describe a scalar without keeping mutable query state on the record.
     * @param string $expression Generated DQL expression, never request input.
     * @param string $alias Validated DTO constructor parameter name.
     * @param string $type DBAL result conversion name, which may differ from the source column type.
     * @param string $phpType Non-null public PHP type, including a union for BIGINT.
     * @param bool $nullable Whether a populated group can contain SQL NULL for this value.
     * @param bool $emptyIsNull Whether an ungrouped aggregate over zero rows returns NULL.
     * @return void
     */
    public function __construct(string $expression, string $alias, string $type, string $phpType, bool $nullable, bool $emptyIsNull)
    {
        $this->expression = $expression;
        $this->alias = $alias;
        $this->type = $type;
        $this->phpType = $phpType;
        $this->nullable = $nullable;
        $this->emptyIsNull = $emptyIsNull;
    }

    /** Determine NULL behavior after the caller has finished choosing grouping fields.
     * @param bool $grouped Whether the report groups matching input rows.
     * @return bool Whether a selected result can be NULL.
     */
    public function canBeNull(bool $grouped): bool
    {
        return $this->nullable || (!$grouped && $this->emptyIsNull);
    }

    /** Convert one raw scalar exactly once, without hydrating a mapped entity.
     * Integer validation precedes DBAL's cast so counts and integer extrema cannot wrap or truncate.
     * Decimal conversion retains the driver's digits; it cannot restore SQLite floating-point precision.
     * @param mixed $value Raw value supplied by Doctrine's scalar hydrator.
     * @param AbstractPlatform $platform Platform used by the source connection.
     * @return mixed Value matching the declared PHP result type, or NULL.
     * @throws UnexpectedValueException If an integer is malformed/out of range or a float is not finite.
     * @throws \Exception If the mapped DBAL type rejects the stored scalar.
     */
    public function convert(mixed $value, AbstractPlatform $platform): mixed
    {
        if ($value !== null && $this->phpType === 'int') {
            if ((!is_int($value) && !is_string($value)) || filter_var($value, FILTER_VALIDATE_INT) === false) {
                throw new UnexpectedValueException('Aggregate result '.$this->alias.' exceeds the PHP integer range or is not an integer.');
            }
        }
        $converted = Type::getType($this->type)->convertToPHPValue($value, $platform);
        if ($converted !== null && in_array($this->type, [Types::FLOAT, Types::SMALLFLOAT], true) && !is_finite($converted)) {
            throw new UnexpectedValueException('Aggregate result '.$this->alias.' must be a finite float.');
        }
        return $converted;
    }
}
