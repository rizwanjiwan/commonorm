<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;

/** Observe persistence timing without adding writes or callbacks to generated fixture models. */
final class PersistenceObserver
{
    /** Number of explicit manager flush attempts, including attempts that fail. */
    private int $flushes = 0;
    /** Number of new models registered through Doctrine's persistence boundary. */
    private int $persists = 0;
    /** Number of successfully inserted ORM models; native DBAL inserts do not dispatch this event. */
    private int $inserts = 0;

    /** Record an attempted flush before Doctrine checks or writes the pending work.
     * @param PreFlushEventArgs $event Manager whose pending work is about to be checked.
     * @return void
     */
    public function preFlush(PreFlushEventArgs $event): void { $this->flushes++; }

    /** Record normal prePersist callbacks, which are allowed before an explicit flush.
     * @param PrePersistEventArgs $event New model and its owning manager.
     * @return void
     */
    public function prePersist(PrePersistEventArgs $event): void { $this->persists++; }

    /** Record a completed ORM insertion after its generated identifier has been assigned.
     * @param PostPersistEventArgs $event Inserted model and its owning manager.
     * @return void
     */
    public function postPersist(PostPersistEventArgs $event): void { $this->inserts++; }

    /** Read the number of attempted flushes since construction or reset.
     * @return int Observed flush attempts.
     */
    public function getFlushCount(): int { return $this->flushes; }

    /** Read the number of new models registered since construction or reset.
     * @return int Observed prePersist events.
     */
    public function getPersistCount(): int { return $this->persists; }

    /** Read the number of completed ORM insertions since construction or reset.
     * @return int Observed postPersist events.
     */
    public function getInsertCount(): int { return $this->inserts; }

    /** Exclude fixture setup events from subsequent behavioral assertions.
     * @return void
     */
    public function reset(): void
    {
        $this->flushes = 0;
        $this->persists = 0;
        $this->inserts = 0;
    }
}
