<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Types;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;
use UnexpectedValueException;

/** Converts public labels to unchanged zero-based Propel ordinals at the DBAL boundary. */
class OrdinalEnumType extends Type
{
    /** Standard Doctrine mapping option containing ordered public enum labels. */
    public const string VALUES_OPTION = 'commonormEnumValues';
    /** @var list<string> Immutable storage-order labels. */
    private readonly array $labels;

    /** Configure a column-specific type instance using the XML definition.
     * @param list<string> $labels Unique labels in their original storage order.
     * @return void
     * @throws InvalidArgumentException If labels are empty, duplicated, or not strings.
     */
    public function __construct(array $labels)
    {
        if ($labels === [] || !array_is_list($labels) || count(array_unique($labels)) !== count($labels)) {
            throw new InvalidArgumentException('Enum labels must be a nonempty ordered list of unique strings.');
        }
        foreach ($labels as $label) {
            if (!is_string($label)) {
                throw new InvalidArgumentException('Enum labels must be strings.');
            }
        }
        $this->labels = $labels;
    }

    /** Read the definition for duplicate registration checks.
     * @return list<string> Original labels in storage order.
     */
    public function getLabels(): array { return $this->labels; }

    /** Use the same physical declaration as imported Propel enum columns.
     * @param array<string, mixed> $column DBAL column definition.
     * @param AbstractPlatform $platform Selected platform.
     * @return string Native integer storage declaration.
     */
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return (new TinyIntType())->getSQLDeclaration($column, $platform);
    }

    /** Bind converted ordinals as integers.
     * @return ParameterType Integer parameter type.
     */
    public function getBindingType(): ParameterType { return ParameterType::INTEGER; }

    /** Check public values before assigning a generated model property.
     * @param string|null $value Label or SQL null.
     * @param list<string> $labels Column-owned accepted values.
     * @return string|null Validated public label.
     * @throws InvalidArgumentException If the label is unknown.
     */
    public static function validateLabel(?string $value, array $labels): ?string
    {
        if ($value !== null && !in_array($value, $labels, true)) {
            throw new InvalidArgumentException('Unknown enum label '.$value.'.');
        }
        return $value;
    }

    /** Convert the public label to its unchanged stored ordinal.
     * @param mixed $value Label or null.
     * @param AbstractPlatform $platform Database platform.
     * @return int|null Stored ordinal.
     * @throws InvalidArgumentException If a value is not an accepted string label.
     */
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('Ordinal enum values must be public string labels.');
        }
        self::validateLabel($value, $this->labels);
        return array_search($value, $this->labels, true);
    }

    /** Reject unknown stored values rather than returning a different label.
     * @param mixed $value Stored integer, numeric string, or null.
     * @param AbstractPlatform $platform Database platform.
     * @return string|null Matching label.
     * @throws UnexpectedValueException If the ordinal is invalid or outside the configured value set.
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value === null) {
            return null;
        }
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $value)) {
            throw new UnexpectedValueException('Invalid stored ordinal enum value.');
        }
        return $this->labels[(int) $value] ?? throw new UnexpectedValueException('Unknown stored ordinal enum value.');
    }
}
