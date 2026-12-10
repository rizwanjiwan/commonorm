<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

/** Immutable projection of validated mappings for release artifacts and runtime caches, without models. */
final class RuntimeMappingInformation
{
    /** Mapping fingerprint shared by the summary and the project-isolated Doctrine metadata namespace. */
    public readonly string $fingerprint;
    /** @var array<array-key, list<string>> DBAL enum names mapped to labels in original ordinal order; PHP coerces numeric names to integer keys. */
    public readonly array $enums;
    /** @var list<string> Physical tables owned by the mapped project. */
    public readonly array $tableNames;

    /** Capture data extracted from validated mappings or checked cache payloads.
     * @param string $fingerprint Identity of project, validation rules, and mapping contents.
     * @param array<array-key, list<string>> $enums Enum definitions in original storage order.
     * @param list<string> $tableNames Physical mapped table names.
     * @return void
     */
    public function __construct(string $fingerprint, array $enums, array $tableNames)
    {
        $this->fingerprint = $fingerprint;
        $this->enums = $enums;
        $this->tableNames = $tableNames;
    }

    /** Convert at the JSON/Symfony serialization boundary; retain only scalar data and lists/maps.
     * @return array{fingerprint: string, enums: array<array-key, list<string>>, tables: list<string>} Cache payload.
     */
    public function toCache(): array
    {
        return ['fingerprint' => $this->fingerprint, 'enums' => $this->enums, 'tables' => $this->tableNames];
    }

    /** Reject incomplete or incompatible stored data before it enters the typed runtime boundary.
     * @param mixed $value Untrusted result returned by the cache pool.
     * @param string $fingerprint Expected identity computed from current files and configuration.
     * @return self|null Complete runtime information, or null to rebuild with full XML validation.
     */
    public static function fromCache(mixed $value, string $fingerprint): ?self
    {
        if (!is_array($value) || ($value['fingerprint'] ?? null) !== $fingerprint
            || !is_array($value['enums'] ?? null) || !is_array($value['tables'] ?? null)
            || !array_is_list($value['tables']) || $value['tables'] === []) {
            return null;
        }
        foreach ($value['tables'] as $table) {
            if (!is_string($table) || $table === '') { return null; }
        }
        foreach ($value['enums'] as $name => $labels) {
            if ((!is_string($name) && !is_int($name)) || (string) $name === ''
                || !is_array($labels) || !array_is_list($labels) || $labels === []) { return null; }
            foreach ($labels as $label) {
                if (!is_string($label)) { return null; }
            }
            if (count(array_unique($labels)) !== count($labels)) { return null; }
        }
        return new self($fingerprint, $value['enums'], $value['tables']);
    }
}
