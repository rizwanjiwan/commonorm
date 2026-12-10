<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

use InvalidArgumentException;
use LogicException;

/** Completed child lists for an explicit set of owner keys, including known empty lists.
 * Membership and list order stay fixed; the returned Doctrine entities remain mutable.
 * No connection or manager is retained, and an empty list does not prove owner existence.
 * @template TKey of int|string
 * @template TEntity of EntityInterface
 */
final class ChildLookup
{
    /** DBAL owner-key type used to validate subsequent reads. */
    private readonly string $type;
    /** @var list<TKey> Unique owner keys in first-request order and representation. */
    private readonly array $requestedIds;
    /** @var array<string, list<TEntity>> Serialized normalized keys mapped to complete child lists. */
    private readonly array $childrenByKey;
    /** @var list<TKey> Requested owner keys with no matching children, in request order. */
    private readonly array $emptyIds;

    /** Freeze complete membership without copying or detaching the managed child entities.
     * @internal Repositories supply lists keyed by serialize(PrimaryKeyLookup::normalizeId($id, $type)).
     * @param string $type Supported DBAL owner identifier type.
     * @param list<TKey> $requestedIds Original requested keys, including duplicates.
     * @param array<string, list<TEntity>> $childrenByKey Selected children in database primary-key order.
     * @return void
     * @throws InvalidArgumentException If the request, keys, lists, or entities are invalid, or a result key was not requested.
     * @throws LogicException If the owner-key type has no supported batch identity contract.
     */
    public function __construct(string $type, array $requestedIds, array $childrenByKey)
    {
        if (!in_array($type, PrimaryKeyLookup::SUPPORTED_TYPES, true)) {
            throw new LogicException('Unsupported batch owner-key type '.$type.'.');
        }
        if (!array_is_list($requestedIds)) {
            throw new InvalidArgumentException('Batch owner keys must be supplied as a list.');
        }
        $requestedByKey = [];
        foreach ($requestedIds as $id) {
            $key = serialize(PrimaryKeyLookup::normalizeId($id, $type));
            if (!array_key_exists($key, $requestedByKey)) { $requestedByKey[$key] = $id; }
        }
        foreach ($childrenByKey as $key => $children) {
            if (!array_key_exists($key, $requestedByKey) || !is_array($children) || !array_is_list($children)) {
                throw new InvalidArgumentException('Child batches require lists for requested owner keys only.');
            }
            foreach ($children as $child) {
                if (!$child instanceof EntityInterface) {
                    throw new InvalidArgumentException('Child batches require mapped entities.');
                }
            }
        }
        $completed = [];
        $emptyIds = [];
        foreach ($requestedByKey as $key => $id) {
            $children = $childrenByKey[$key] ?? [];
            $completed[$key] = $children;
            if ($children === []) { $emptyIds[] = $id; }
        }
        $this->type = $type;
        $this->requestedIds = array_values($requestedByKey);
        $this->childrenByKey = $completed;
        $this->emptyIds = $emptyIds;
    }

    /** Read a requested owner's complete child list without executing SQL.
     * @param TKey $id Requested owner key; BIGINT accepts equivalent decimal spellings.
     * @return list<TEntity> Children in primary-key order, or an empty list for a requested owner without matches.
     * @throws InvalidArgumentException If the key has an invalid type/value or was never requested.
     */
    public function get(int|string $id): array
    {
        $key = serialize(PrimaryKeyLookup::normalizeId($id, $this->type));
        if (!array_key_exists($key, $this->childrenByKey)) {
            throw new InvalidArgumentException('This owner key was not requested in the lookup.');
        }
        return $this->childrenByKey[$key];
    }

    /** Read the unique request without changing key types or first-occurrence spelling.
     * @return list<TKey> Owner keys in first-request order.
     */
    public function getRequestedIds(): array { return $this->requestedIds; }

    /** Read keys with no matching children; existing and nonexistent owners can both appear here.
     * @return list<TKey> Known empty owner keys in first-request order and representation.
     */
    public function getEmptyIds(): array { return $this->emptyIds; }
}
