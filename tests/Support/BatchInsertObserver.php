<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\Event\PostLoadEventArgs;
use rizwanjiwan\commonorm\EntityInterface;

/** Simulate a later fixture insert between a batch's entity selection and its scalar collation check. */
final class BatchInsertObserver
{
    /** @var class-string<EntityInterface> Independent fixture model with an assigned string key. */
    private readonly string $modelClass;
    /** Identifier inserted after the first matching entity has been hydrated. */
    private readonly string $insertedId;
    /** Prevent repeated lifecycle events from inserting the same fixture row again. */
    private bool $inserted = false;

    /** Configure a single deterministic write without an anonymous lifecycle callback.
     * @param class-string<EntityInterface> $modelClass Generated fixture model.
     * @param string $insertedId Complete string key absent when selection starts.
     * @return void
     */
    public function __construct(string $modelClass, string $insertedId)
    {
        $this->modelClass = $modelClass;
        $this->insertedId = $insertedId;
    }

    /** Insert directly into the isolated fixture after its SELECT, outside ORM pending state.
     * This models a later database write without depending on thread scheduling or a second
     * connection to an in-memory SQLite database. No production table or connection is used.
     * @param PostLoadEventArgs $event Entity and owning fixture manager.
     * @return void
     * @throws \Doctrine\DBAL\Exception If the fixture insertion fails.
     */
    public function postLoad(PostLoadEventArgs $event): void
    {
        $class = $this->modelClass;
        if (!$this->inserted && $event->getObject() instanceof $class) {
            $this->inserted = true;
            $connection = $event->getObjectManager()->getConnection();
            $connection->executeStatement('INSERT INTO '.$connection->quoteIdentifier($class::TABLE_NAME)
                .' ('.$connection->quoteIdentifier($class::COL_ACCOUNT_KEY).', '.$connection->quoteIdentifier($class::COL_LABEL)
                .') VALUES (?, ?)', [$this->insertedId, 'Concurrent insert']);
        }
    }
}
