<?php

declare(strict_types=1);

namespace <namespace>;

use Doctrine\Common\DataFixtures\FixtureInterface;
use Doctrine\Persistence\ObjectManager;

/** Creates application-owned example or seed records through generated typed models. */
class <className> implements FixtureInterface
{
    /** Populate the fixture database; declare DependentFixtureInterface when ordering is required.
     * @param ObjectManager $manager Doctrine manager supplied by the fixture executor.
     * @return void
     * @throws \Exception If record creation or flush fails.
     */
    public function load(ObjectManager $manager): void
    {
        // Construct concrete entities with named setters, persist them, then flush the manager.
        throw new \LogicException('Implement this fixture before loading it.');
    }
}
