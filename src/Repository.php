<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use InvalidArgumentException;
use rizwanjiwan\commonorm\Query\Query;
use TypeError;

/** Shared persistence boundary; model-specific repositories provide a typed query.
 * @template T of EntityInterface
 * @extends EntityRepository<T>
 */
abstract class Repository extends EntityRepository
{
    /** Keep every expanded IN list below SQLite's legacy 999-variable limit. */
    private const int BATCH_PARAMETER_LIMIT = 900;

    protected readonly EntityManagerInterface $entityManager;

    /** Receive the manager and mapping through Doctrine's existing repository factory.
     * @param EntityManagerInterface $entityManager Manager owning this repository.
     * @param ClassMetadata<T> $metadata Mapped concrete entity.
     * @return void
     */
    public function __construct(EntityManagerInterface $entityManager, ClassMetadata $metadata)
    {
        parent::__construct($entityManager, $metadata);
        $this->entityManager = $entityManager;
    }

    /** Start a new concrete model query.
     * @return Query<T> Independent query using this repository's manager.
     */
    abstract public function query(): Query;

    /** Fetch a completed batch through Doctrine, with no repository or manager-level absence cache.
     * Validate and deduplicate the full input before the first query. Selecting the scalar key
     * alongside each managed entity avoids invoking getters through lazy derived-ID associations.
     * This reads database membership and reuses managed objects without flushing or refreshing;
     * assigned-key pending inserts remain absent until flushed. Each chunk is a separate read.
     * @template TKey of int|string
     * @param list<TKey> $ids Complete scalar keys in requested order.
     * @param string $expression Generated root field or owning-association IDENTITY expression.
     * @param string $type Supported mapped DBAL identifier type.
     * @return PrimaryKeyLookup<TKey, T> Immutable membership and original managed entity references.
     * @throws InvalidArgumentException If input is invalid or a collation alias cannot be correlated exactly.
     * @throws \LogicException If the identifier type is unsupported.
     * @throws \Exception If mapping, conversion, query execution, or hydration fails.
     */
    protected function findPrimaryKeys(array $ids, string $expression, string $type): PrimaryKeyLookup
    {
        if (!array_is_list($ids)) {
            throw new InvalidArgumentException('Batch primary keys must be supplied as a list.');
        }
        $normalizedIds = [];
        foreach ($ids as $id) {
            $normalized = PrimaryKeyLookup::normalizeId($id, $type);
            $normalizedIds[serialize($normalized)] = $normalized;
        }
        // Do not resolve a platform or open a lazy connection for an empty request.
        if ($normalizedIds === []) { return new PrimaryKeyLookup($type, $ids, []); }
        $foundByKey = [];
        $identifierType = Type::getType($type);
        $platform = $this->entityManager->getConnection()->getDatabasePlatform();
        foreach (array_chunk($normalizedIds, self::BATCH_PARAMETER_LIMIT, true) as $chunk) {
            $values = array_values($chunk);
            $bindingType = is_int($values[0]) ? ArrayParameterType::INTEGER
                : ($type === Types::ASCII_STRING ? ArrayParameterType::ASCII : ArrayParameterType::STRING);
            $query = $this->createQueryBuilder('e')->addSelect($expression.' AS primaryKey')
                ->where($expression.' IN (:commonorm_ids)')->setParameter('commonorm_ids', $values, $bindingType);
            // Mixed ORM hydration rows are a Doctrine payload. Consume them here and retain
            // only the scalar-keyed entity map across the completed-result boundary.
            $rows = $query->getQuery()->getResult();
            $matchedKeys = [];
            foreach ($rows as $row) {
                // IDENTITY() projections are untyped DQL scalars; restore the mapped PHP type
                // explicitly before correlating, including multi-level derived BIGINT keys.
                $id = $identifierType->convertToPHPValue($row['primaryKey'], $platform);
                $key = serialize(PrimaryKeyLookup::normalizeId($id, $type));
                if (!array_key_exists($key, $chunk)) {
                    throw new InvalidArgumentException('Batch keys matched a different stored identifier; string keys must use the stored spelling.');
                }
                $matchedKeys[$key] = true;
                $foundByKey[$key] = $row[0];
            }
            if ($rows !== [] && $bindingType !== ArrayParameterType::INTEGER && $type !== Types::BIGINT) {
                $unresolved = [];
                foreach ($chunk as $key => $id) {
                    if (!isset($matchedKeys[$key])) { $unresolved[$key] = $id; }
                }
                if ($unresolved !== []) {
                    // A case/accent-insensitive collation can match both a canonical request
                    // and an alias to the same row. Check unresolved text in one bounded query
                    // so that alias never becomes an incorrect "known missing" entry.
                    $check = clone $query;
                    $check->select($expression.' AS primaryKey')
                        ->setParameter('commonorm_ids', array_values($unresolved), $bindingType);
                    foreach ($check->getQuery()->getScalarResult() as $row) {
                        $id = $identifierType->convertToPHPValue($row['primaryKey'], $platform);
                        $key = serialize(PrimaryKeyLookup::normalizeId($id, $type));
                        // Only an originally found row proves an alias in this chunk. A row
                        // inserted after selection must not change its completed membership.
                        if (isset($matchedKeys[$key])) {
                            throw new InvalidArgumentException('String batch keys must use the stored spelling of each identifier.');
                        }
                    }
                }
            }
        }
        return new PrimaryKeyLookup($type, $ids, $foundByKey);
    }

    /** Fetch complete child lists through one generated owning relationship, without initializing parent collections.
     * Validate and deduplicate the full request before SQL. Group using stored foreign-key scalars,
     * rather than entity getters, so lazy or edited relationships cannot change selected membership.
     * Each bounded chunk is a separate database read. Managed objects retain unflushed edits;
     * pending inserts are not included, and no manager or repository cache records empty lists.
     * @template TKey of int|string
     * @param list<TKey> $ids Complete owner keys in requested order.
     * @param string $expression Generated owning-association IDENTITY expression.
     * @param string $type Supported mapped DBAL owner-key type.
     * @return ChildLookup<TKey, T> Complete lists ordered by every child primary-key component ascending.
     * @throws InvalidArgumentException If input is invalid or text keys cannot be correlated exactly.
     * @throws \LogicException If the owner-key type is unsupported.
     * @throws \Exception If mapping, conversion, query execution, or hydration fails.
     */
    protected function findChildrenByOwnerKeys(array $ids, string $expression, string $type): ChildLookup
    {
        if (!array_is_list($ids)) {
            throw new InvalidArgumentException('Batch owner keys must be supplied as a list.');
        }
        $normalizedIds = [];
        foreach ($ids as $id) {
            $normalized = PrimaryKeyLookup::normalizeId($id, $type);
            $normalizedIds[serialize($normalized)] = $normalized;
        }
        // Empty requests must work without resolving a platform or opening a lazy connection.
        if ($normalizedIds === []) { return new ChildLookup($type, $ids, []); }
        $childrenByKey = [];
        $identifierType = Type::getType($type);
        $platform = $this->entityManager->getConnection()->getDatabasePlatform();
        $metadata = $this->entityManager->getClassMetadata($this->getClassName());
        foreach (array_chunk($normalizedIds, self::BATCH_PARAMETER_LIMIT, true) as $chunk) {
            $values = array_values($chunk);
            $bindingType = is_int($values[0]) ? ArrayParameterType::INTEGER
                : ($type === Types::ASCII_STRING ? ArrayParameterType::ASCII : ArrayParameterType::STRING);
            // An explicit entity result alias also enables mixed hydration for association-only models.
            $query = $this->createQueryBuilder('e')->select('e AS child')->addSelect($expression.' AS ownerKey')
                ->where($expression.' IN (:commonorm_owner_ids)')->setParameter('commonorm_owner_ids', $values, $bindingType);
            foreach ($metadata->getIdentifierFieldNames() as $field) {
                $query->addOrderBy($metadata->hasAssociation($field) ? 'IDENTITY(e.'.$field.')' : 'e.'.$field, 'ASC');
            }
            // Mixed hydration rows are a Doctrine payload, consumed only at this boundary.
            $rows = $query->getQuery()->getResult();
            $matchedKeys = [];
            foreach ($rows as $row) {
                // IDENTITY() projections need explicit DBAL conversion, including derived BIGINT keys.
                $id = $identifierType->convertToPHPValue($row['ownerKey'], $platform);
                $key = serialize(PrimaryKeyLookup::normalizeId($id, $type));
                if (!array_key_exists($key, $chunk)) {
                    throw new InvalidArgumentException('Batch owner keys matched a different stored identifier; string keys must use the stored spelling.');
                }
                $matchedKeys[$key] = true;
                $childrenByKey[$key][] = $row['child'];
            }
            if ($rows !== [] && $bindingType !== ArrayParameterType::INTEGER && $type !== Types::BIGINT) {
                $unresolved = [];
                foreach ($chunk as $key => $id) {
                    if (!isset($matchedKeys[$key])) { $unresolved[$key] = $id; }
                }
                if ($unresolved !== []) {
                    // A collation alias beside its stored spelling must not become a false empty list.
                    // Check only bounded unresolved keys and do not add rows from this later read.
                    $check = clone $query;
                    $check->select($expression.' AS ownerKey')->resetDQLPart('orderBy')
                        ->setParameter('commonorm_owner_ids', array_values($unresolved), $bindingType);
                    foreach ($check->getQuery()->getScalarResult() as $row) {
                        $id = $identifierType->convertToPHPValue($row['ownerKey'], $platform);
                        $key = serialize(PrimaryKeyLookup::normalizeId($id, $type));
                        if (isset($matchedKeys[$key])) {
                            throw new InvalidArgumentException('String batch owner keys must use the stored spelling of each identifier.');
                        }
                    }
                }
            }
        }
        return new ChildLookup($type, $ids, $childrenByKey);
    }

    /** Register one new or managed model without flushing the owning manager.
     * Uses Doctrine's normal persistence rules, including prePersist callbacks and explicit
     * mapping cascades. New IDENTITY models receive their generated identifiers at flush.
     * The caller owns flush/clear boundaries and any transaction; this method does not commit,
     * retry writes, or flush unrelated pending work. Do not supply detached models after clear
     * or manager replacement. Generated composite identifiers have a stricter override.
     * @param T $model New or managed model belonging to this repository.
     * @return void
     * @throws TypeError If a different entity is supplied.
     * @throws \Exception If Doctrine rejects the model, mapping, or closed manager.
     */
    public function persist(EntityInterface $model): void
    {
        $this->assertModel($model);
        $this->entityManager->persist($model);
    }

    /** Persist one model and immediately flush its manager's entire unit of work.
     * This also writes unrelated pending changes. Use persist() with an explicit manager
     * flush when the caller needs a bounded group of writes. Generated composite identifiers
     * with a missing native component override this operation with an immediate DBAL insert.
     * @param T $model Model belonging to this repository.
     * @return void
     * @throws TypeError If a different entity is supplied.
     * @throws \Exception If Doctrine cannot persist or flush; discard a closed manager afterwards.
     */
    public function save(EntityInterface $model): void
    {
        $this->assertModel($model);
        $this->entityManager->persist($model);
        $this->entityManager->flush();
    }

    /** Remove one model with foreign-key checks enabled.
     * @param T $model Managed model belonging to this repository.
     * @return void
     * @throws TypeError If a different entity is supplied.
     * @throws \Exception If removal or flush fails.
     */
    public function remove(EntityInterface $model): void
    {
        $this->assertModel($model);
        $this->entityManager->remove($model);
        $this->entityManager->flush();
    }

    /** Enforce the generic model constraint at runtime.
     * @param EntityInterface $model Candidate model.
     * @return void
     * @phpstan-assert T $model
     * @throws TypeError If the repository metadata names another model.
     */
    protected function assertModel(EntityInterface $model): void
    {
        $class = $this->getClassName();
        if (!$model instanceof $class) {
            throw new TypeError(static::class.' expects '.$class.'; received '.$model::class.'.');
        }
    }
}
