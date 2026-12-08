<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use rizwanjiwan\commonorm\Query\Query;
use TypeError;

/** Shared persistence boundary; model-specific repositories provide a typed query.
 * @template T of EntityInterface
 * @extends EntityRepository<T>
 */
abstract class Repository extends EntityRepository
{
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

    /** Persist one model and flush its manager's unit of work.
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
