<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\ORM\Event\PostLoadEventArgs;
use RuntimeException;

/** Simulate an application listener failure inside Doctrine hydration without replacing its services. */
class FailingLoadObserver
{
    /** Fail once so a later verification read can establish that the caller connection is still usable. */
    private bool $fail = true;

    /** Reject the first hydrated entity at the same boundary as an application postLoad hook.
     * @param PostLoadEventArgs $event Native entity hydration event.
     * @return void
     * @throws RuntimeException On the first load only.
     */
    public function postLoad(PostLoadEventArgs $event): void
    {
        if ($this->fail) {
            $this->fail = false;
            throw new RuntimeException('Fixture postLoad failure.');
        }
    }
}
