<?php

declare(strict_types=1);

namespace Tests;

use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Verifies owning and derived-key relationships using a small independently specified fixture schema. */
class RelationshipsTest extends PackageTestCase
{
    /** Persist and query scalar/derived identifiers through actual generated association methods.
     * @return void
     * @throws \Exception If mapping, generation, or persistence fails.
     */
    public function testDerivedIdentifierAssociationsAndFreshManagers(): void
    {
        $path = $this->configuration->root.'/relationships.xml';
        file_put_contents($path, <<<'XML'
<database name="default">
  <table name="owners" phpName="Owner">
    <column name="id" type="INTEGER" primaryKey="true" autoIncrement="true" required="true"/>
    <column name="name" type="VARCHAR" size="80" required="true"/>
  </table>
  <table name="profiles" phpName="Profile">
    <column name="owner_id" phpName="OwnerId" type="INTEGER" primaryKey="true" required="true"/>
    <column name="description" type="VARCHAR" size="80"/>
    <foreign-key foreignTable="owners" phpName="Owner"><reference local="owner_id" foreign="id"/></foreign-key>
  </table>
  <table name="entries" phpName="Entry">
    <column name="id" type="INTEGER" primaryKey="true" autoIncrement="true" required="true"/>
    <column name="profile_id" phpName="ProfileOwnerId" type="INTEGER" required="true"/>
    <foreign-key foreignTable="profiles" phpName="Profile"><reference local="profile_id" foreign="owner_id"/></foreign-key>
  </table>
  <table name="notes" phpName="Note">
    <column name="owner_id" phpName="OwnerId" type="INTEGER" primaryKey="true" required="true"/>
    <column name="slot" type="INTEGER" primaryKey="true" required="true"/>
    <foreign-key foreignTable="owners" phpName="Owner"><reference local="owner_id" foreign="id"/></foreign-key>
  </table>
</database>
XML);
        (new PropelImporter($this->configuration))->import($path, $this->configuration);
        (new Generator($this->configuration))->build();
        $manager = $this->createSchema();
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $entryClass = $this->generated('entities\\Entry');
        $entryQuery = $this->generated('query\\EntryQuery');
        $owner = (new $ownerClass())->setName('First owner');
        $ownerClass::getRepository($manager)->save($owner);
        $noteClass = $this->generated('entities\\Note');
        $noteQuery = $this->generated('query\\NoteQuery');
        $noteClass::getRepository($manager)->save((new $noteClass())->setOwner($owner)->setSlot(1));
        $noteClass::getRepository($manager)->save((new $noteClass())->setOwner($owner)->setSlot(2));
        self::assertSame(2, $noteQuery::create()->count());
        $profile = (new $profileClass())->setOwner($owner)->setDescription('Derived primary key');
        $profileClass::getRepository($manager)->save($profile);
        $entry = (new $entryClass())->setProfile($profile);
        $entryClass::getRepository($manager)->save($entry);
        self::assertSame($owner->getId(), $entry->getProfileOwnerId());
        self::assertSame(1, $entryQuery::create()->filterByProfile($profile)->count());
        $manager->clear();
        $loaded = $entryQuery::create()->joinProfile(true)->requireOne();
        self::assertSame('Derived primary key', $loaded->getProfile()->getDescription());
        $second = (new $entryClass())->setProfileOwnerId($owner->getId());
        $entryClass::getRepository()->save($second);
        self::assertSame(2, $entryQuery::create()->filterByProfileOwnerId($owner->getId())->count());
        $fresh = $this->project->createManager($manager->getConnection());
        self::assertSame($manager->getConnection(), $fresh->getConnection());
        self::assertNotSame($entryClass::getRepository($manager), $entryClass::getRepository($fresh));
        self::assertNotSame($loaded, $entryQuery::create($fresh)->filterById($loaded->getId())->requireOne());
        Scope::useManager($fresh);
        self::assertSame(2, $entryQuery::create()->count());
    }

    /** A generated concrete factory extension must be used by the project bootstrap.
     * @return void
     * @throws \Exception If generation or manager creation fails.
     */
    public function testConcreteFactoryCustomizationIsHonored(): void
    {
        $this->buildReference();
        $path = $this->configuration->sourceDirectory.'/EntityManagerFactory.php';
        $source = str_replace("\n}\n", <<<'PHP'

    /** Number of managers created through this application-owned factory. */
    public static int $created = 0;
    /** Simulate a factory failure before replacement so the healthy job can remain available. */
    public static bool $fail = false;

    /** Observe the inherited creation boundary without replacing its Doctrine configuration.
     * @param \Doctrine\DBAL\Connection|null $connection Explicit caller-owned connection.
     * @return \Doctrine\ORM\EntityManager Fresh manager.
     * @throws \Exception If manager creation fails.
     */
    public function create(?\Doctrine\DBAL\Connection $connection = null): \Doctrine\ORM\EntityManager
    {
        if (self::$fail) { throw new \RuntimeException('Test factory failure.'); }
        self::$created++;
        return parent::create($connection);
    }
}

PHP, file_get_contents($path));
        file_put_contents($path, $source);
        $first = $this->project->getDefaultManager();
        $class = $this->generated('EntityManagerFactory');
        self::assertSame(1, $class::$created);
        $second = $this->project->beginJob();
        self::assertSame(2, $class::$created);
        self::assertSame($first->getConnection(), $second->getConnection());
        $class::$fail = true;
        try {
            $this->project->beginJob();
            self::fail('A failed factory must leave the healthy default intact.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Test factory failure.', $exception->getMessage());
            self::assertTrue($second->isOpen());
            self::assertSame($second, $this->project->getDefaultManager());
            self::assertSame($second, Scope::manager());
        }
    }
}
