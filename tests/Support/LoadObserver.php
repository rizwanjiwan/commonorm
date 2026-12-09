<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\Event\PostLoadEventArgs;

/** Count real ORM hydration events without changing generated fixture entities. */
class LoadObserver
{
    private int $loads = 0;

    /** Observe each entity loaded through Doctrine's object hydrator.
     * @param PostLoadEventArgs $event Loaded entity and its owning manager.
     * @return void
     */
    public function postLoad(PostLoadEventArgs $event): void { $this->loads++; }

    /** Read the number of entity load events received since construction.
     * @return int Observed entity load count.
     */
    public function count(): int { return $this->loads; }
}
