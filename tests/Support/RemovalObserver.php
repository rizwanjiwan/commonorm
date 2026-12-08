<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\Event\PreRemoveEventArgs;

/** Record actual Doctrine lifecycle calls without changing the generated test entities. */
class RemovalObserver
{
    private int $removals = 0;

    /** Observe each entity scheduled through EntityManager::remove().
     * @param PreRemoveEventArgs $event Entity and manager participating in this removal.
     * @return void
     */
    public function preRemove(PreRemoveEventArgs $event): void { $this->removals++; }

    /** Read the number of ORM removal events received so far.
     * @return int Observed removal count.
     */
    public function count(): int { return $this->removals; }
}
