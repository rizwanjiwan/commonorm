<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

use Doctrine\DBAL\Types\Types;
use InvalidArgumentException;
use LogicException;
use rizwanjiwan\commonorm\Types\TinyIntType;

/** Completed primary-key membership with explicit absence and no connection or manager reference.
 * Membership and order stay fixed; the returned Doctrine entities remain mutable.
 * @template TKey of int|string
 * @template TEntity of EntityInterface
 */
final class PrimaryKeyLookup
{
    /** @internal Primitive DBAL identities supported by the generator and batch normalization. */
    public const array SUPPORTED_TYPES = [
        Types::INTEGER, Types::SMALLINT, TinyIntType::NAME, Types::BIGINT,
        Types::STRING, Types::TEXT, Types::ASCII_STRING, Types::GUID,
    ];

    /** DBAL identity type used to validate subsequent reads against the original request. */
    private readonly string $type;
    /** @var list<TKey> Unique requested IDs in first-request order and representation. */
    private readonly array $requestedIds;
    /** @var array<string, TEntity|null> Serialized normalized IDs mapped to their completed membership. */
    private readonly array $modelsByKey;
    /** @var list<TEntity> Found entities in first-request order. */
    private readonly array $results;
    /** @var list<TKey> Missing IDs in first-request order and representation. */
    private readonly array $missingIds;

    /** Freeze a completed batch without copying or detaching its managed entities.
     * @internal Repositories supply a map keyed by serialize(normalizeId($id, $type)).
     * @param string $type Supported DBAL identifier type.
     * @param list<TKey> $requestedIds Original requested identifiers, including any duplicates.
     * @param array<string, TEntity> $foundByKey Found entities indexed by serialized normalized identifiers.
     * @return void
     * @throws InvalidArgumentException If the request is not a list, an ID has an invalid type/value, or the found map contains an unrequested key or invalid entity.
     * @throws LogicException If the identifier type has no supported batch identity contract.
     */
    public function __construct(string $type, array $requestedIds, array $foundByKey)
    {
        if (!in_array($type, self::SUPPORTED_TYPES, true)) {
            throw new LogicException('Unsupported batch primary-key type '.$type.'.');
        }
        if (!array_is_list($requestedIds)) {
            throw new InvalidArgumentException('Batch primary keys must be supplied as a list.');
        }
        $requestedByKey = [];
        foreach ($requestedIds as $id) {
            $key = serialize(self::normalizeId($id, $type));
            if (!array_key_exists($key, $requestedByKey)) { $requestedByKey[$key] = $id; }
        }
        foreach ($foundByKey as $key => $model) {
            if (!array_key_exists($key, $requestedByKey) || !$model instanceof EntityInterface) {
                throw new InvalidArgumentException('Batch results must contain only requested keys and mapped entities.');
            }
        }
        $modelsByKey = [];
        $results = [];
        $missingIds = [];
        foreach ($requestedByKey as $key => $id) {
            $model = $foundByKey[$key] ?? null;
            $modelsByKey[$key] = $model;
            if ($model === null) { $missingIds[] = $id; }
            else { $results[] = $model; }
        }
        $this->type = $type;
        $this->requestedIds = array_values($requestedByKey);
        $this->modelsByKey = $modelsByKey;
        $this->results = $results;
        $this->missingIds = $missingIds;
    }

    /** Read one requested key without executing SQL, even when its row was absent.
     * @param TKey $id Requested identifier; BIGINT accepts equivalent decimal spellings.
     * @return TEntity|null Original entity reference, or null for a requested missing row.
     * @throws InvalidArgumentException If the ID has an invalid type/value or was never requested.
     */
    public function get(int|string $id): ?EntityInterface
    {
        $key = serialize(self::normalizeId($id, $this->type));
        if (!array_key_exists($key, $this->modelsByKey)) {
            throw new InvalidArgumentException('This primary key was not requested in the lookup.');
        }
        return $this->modelsByKey[$key];
    }

    /** Read the unique request without changing ID types or first-occurrence spelling.
     * @return list<TKey> Identifiers in first-request order.
     */
    public function getRequestedIds(): array { return $this->requestedIds; }

    /** Read found entities without querying or refreshing them.
     * @return list<TEntity> Entities in first-request order, excluding missing keys.
     */
    public function getResults(): array { return $this->results; }

    /** Read known absence as observed by this batch; later inserts require a new lookup.
     * @return list<TKey> Absent identifiers in first-request order and representation.
     */
    public function getMissingIds(): array { return $this->missingIds; }

    /** Validate a primitive ID and normalize only its mapped numeric identity.
     * Text keys retain every byte. BIGINT decimal strings normalize signs and zeros using
     * string operations, so unsigned values beyond PHP_INT_MAX never pass through an int or float.
     * Callers serialize the normalized scalar before using it as a PHP array key.
     * @internal Shared by repository query preparation and completed-result membership reads.
     * @param mixed $id Candidate scalar supplied in a batch or read from its result.
     * @param string $type Supported DBAL identifier type.
     * @return int|string Integer for INT types, canonical decimal string for BIGINT, or unchanged text.
     * @throws InvalidArgumentException If the identifier is incompatible with the mapped type.
     * @throws LogicException If this DBAL type has no supported batch identity contract.
     */
    public static function normalizeId(mixed $id, string $type): int|string
    {
        if (!in_array($type, self::SUPPORTED_TYPES, true)) {
            throw new LogicException('Unsupported batch primary-key type '.$type.'.');
        }
        if ($type === Types::BIGINT) {
            if ((!is_int($id) && !is_string($id)) || (is_string($id) && preg_match('/^[+-]?[0-9]+$/D', $id) !== 1)) {
                throw new InvalidArgumentException('BIGINT batch keys require integers or decimal integer strings.');
            }
            $text = (string) $id;
            $negative = str_starts_with($text, '-');
            $digits = ltrim(ltrim($text, '+-'), '0');
            return $digits === '' ? '0' : ($negative ? '-' : '').$digits;
        }
        if (in_array($type, [Types::INTEGER, Types::SMALLINT, TinyIntType::NAME], true)) {
            if (!is_int($id)) { throw new InvalidArgumentException('Integer batch keys require PHP integers.'); }
        } elseif (!is_string($id)) {
            throw new InvalidArgumentException('String batch keys require PHP strings.');
        }
        return $id;
    }
}
