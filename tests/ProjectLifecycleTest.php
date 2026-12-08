<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\Migrations\Events;
use rizwanjiwan\commonorm\EntityInterface;
use rizwanjiwan\commonorm\Runtime\Project;
use rizwanjiwan\commonorm\Runtime\Scope;
use Tests\Support\CheckpointTestCase;

/** Exercise worker boundaries, repository ownership, and failed-flush recovery on a real connection. */
class ProjectLifecycleTest extends CheckpointTestCase
{
    /** Clearing static scope does not discard the project's default; an explicit replacement updates both.
     * @return void
     * @throws \Exception If manager creation or a generated query fails.
     */
    public function testDefaultRebindingAndExplicitReplacementStayConsistent(): void
    {
        $original = $this->project->getDefaultManager();
        Scope::reset();
        self::assertFalse(Scope::isCurrent($original));
        self::assertSame($original, $this->project->getDefaultManager());
        self::assertSame($original, Scope::manager());
        $replacement = $this->project->createManager($original->getConnection());
        $this->project->useManager($replacement);
        self::assertSame($replacement, $this->project->getDefaultManager());
        self::assertSame($replacement, Scope::manager());
        self::assertTrue($original->isOpen(), 'Explicit injection must not close a caller-owned manager.');
        $class = $this->generated('entities\\WorkItem');
        self::assertInstanceOf(EntityInterface::class, new $class());
        self::assertSame($class::getRepository($replacement), $class::getRepository());
        self::assertNotSame($class::getRepository($original), $class::getRepository());
        self::assertSame(6, $class::getRepository()->query()->count());
    }

    /** Rebinding a previously used manager must not attach another migration listener.
     * @return void
     * @throws \Exception If manager initialization fails.
     */
    public function testRebindingDoesNotDuplicateMigrationListeners(): void
    {
        $first = $this->project->getDefaultManager();
        $second = $this->project->createManager($first->getConnection());
        foreach ([$first, $first, $second, $first] as $manager) { $this->project->useManager($manager); }
        foreach ([$first, $second] as $manager) {
            self::assertCount(1, $manager->getEventManager()->getListeners(Events::onMigrationsVersionExecuting));
            self::assertCount(1, $manager->getEventManager()->getListeners(Events::onMigrationsVersionExecuted));
        }
    }

    /** A job boundary discards pending object changes while retaining the caller's connection and transaction.
     * @return void
     * @throws \Exception If a connection or generated query fails.
     */
    public function testBeginJobUsesFreshIdentityMapWithoutClosingTransaction(): void
    {
        $first = $this->project->getDefaultManager();
        $connection = $first->getConnection();
        $class = $this->generated('entities\\WorkItem');
        $repository = $class::getRepository();
        $model = $repository->query()->filterByName('primary-match')->requireOne();
        $model->setName('unflushed');
        $connection->beginTransaction();
        try {
            $second = $this->project->beginJob();
            self::assertNotSame($first, $second);
            self::assertFalse($first->isOpen());
            self::assertTrue($second->isOpen());
            self::assertSame($connection, $second->getConnection());
            self::assertTrue($connection->isTransactionActive());
            self::assertSame($second, Scope::manager());
            self::assertNotSame($repository, $class::getRepository());
            $fresh = $class::getRepository()->query()->filterByName('primary-match')->requireOne();
            self::assertNotSame($model, $fresh);
            self::assertSame('primary-match', $fresh->getName());
            self::assertSame(6, $class::getRepository()->query()->count());
        } finally {
            $connection->rollBack();
        }
    }

    /** Failure recovery creates an empty unit of work and never replays the rejected insert.
     * @return void
     * @throws \Exception If verification or recovery fails unexpectedly.
     */
    public function testFailedFlushRecoveryKeepsConnectionAndDoesNotRetry(): void
    {
        $first = $this->project->getDefaultManager();
        $connection = $first->getConnection();
        $class = $this->generated('entities\\WorkItem');
        $rejected = new $class();
        try {
            $class::getRepository()->save($rejected);
            self::fail('Required name and tenant fields must reject this insert.');
        } catch (NotNullConstraintViolationException) {
            self::assertFalse($first->isOpen());
        }
        try {
            $this->project->getDefaultManager();
            self::fail('A closed default requires explicit recovery.');
        } catch (\LogicException) {
            self::assertFalse($first->isOpen());
        }
        $second = $this->project->recoverAfterFailure();
        self::assertNotSame($first, $second);
        self::assertSame($connection, $second->getConnection());
        self::assertSame($second, Scope::manager());
        self::assertFalse($second->contains($rejected));
        $second->flush();
        self::assertSame(6, $class::getRepository()->query()->count());
        self::assertSame($second, $this->project->recoverAfterFailure());
    }

    /** A failed nested ORM flush leaves the outer transaction under the caller's control.
     * @return void
     * @throws \Exception If transaction setup or recovery verification fails.
     */
    public function testRecoveryDoesNotResolveCallerTransaction(): void
    {
        $previous = $this->project->getDefaultManager();
        $connection = $previous->getConnection();
        $connection->beginTransaction();
        try {
            $class = $this->generated('entities\\WorkItem');
            try {
                $class::getRepository()->save(new $class());
                self::fail('Missing required values must reject this insert.');
            } catch (NotNullConstraintViolationException) {
                self::assertFalse($previous->isOpen());
            }
            $fresh = $this->project->recoverAfterFailure();
            self::assertSame($connection, $fresh->getConnection());
            self::assertTrue($connection->isTransactionActive());
            self::assertSame(1, $connection->getTransactionNestingLevel());
        } finally {
            $connection->rollBack();
        }
        self::assertFalse($connection->isTransactionActive());
        self::assertSame(6, $class::getRepository()->query()->count());
    }

    /** Closed-manager injection fails before the healthy default or static binding is replaced.
     * @return void
     * @throws \Exception If fixture manager initialization fails.
     */
    public function testClosedInjectionLeavesHealthyDefaultAvailable(): void
    {
        $healthy = $this->project->getDefaultManager();
        $closed = $this->project->createManager($healthy->getConnection());
        $closed->close();
        try {
            $this->project->useManager($closed);
            self::fail('A closed default must not be accepted.');
        } catch (\LogicException) {
            self::assertSame($healthy, $this->project->getDefaultManager());
            self::assertSame($healthy, Scope::manager());
        }
    }

    /** Reset releases only the owning project's default and leaves caller-owned connections usable.
     * @return void
     * @throws \Exception If connection or manager initialization fails.
     */
    public function testResetDoesNotClearAnotherProjectsScopeOrCloseConnections(): void
    {
        $original = $this->project->getDefaultManager();
        $connection = $original->getConnection();
        $other = new Project($this->configuration->root, $this->configuration);
        $active = $other->getDefaultManager();
        $this->project->reset();
        self::assertFalse($original->isOpen());
        self::assertSame($active, Scope::manager());
        self::assertSame(6, $connection->fetchOne('SELECT COUNT(*) FROM work_items'));
        $other->reset();
        self::assertFalse($active->isOpen());
        self::assertFalse(Scope::isCurrent($active));
        $this->expectException(\LogicException::class);
        Scope::manager();
    }
}
