<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\Scope;

/** Exercise typed association identifiers with independent XML models and real, cold identity maps. */
class AssociationReferencesTest extends PackageTestCase
{
    /** SQL records belong only to the disposable fixture connection. */
    private TestHandler $queries;

    /** Cover Doctrine's supported primitive identifiers, including BIGINT accepted as a numeric string.
     * @return iterable<string, array{string, int|string}> DBAL type and assigned identifier.
     */
    public static function identifierTypes(): iterable
    {
        yield 'integer' => ['integer', 17];
        yield 'smallint' => ['smallint', 17];
        yield 'string' => ['string', 'owner-key'];
        yield 'guid' => ['guid', '1d5e0fe0-88cf-4f59-9833-5affdfab2c18'];
        yield 'bigint integer' => ['bigint', 9223372036854775806];
        yield 'bigint numeric string' => ['bigint', '9223372036854775806'];
    }

    /** Cold scalar setters must load typed parents, reuse identity, and preserve actual foreign keys.
     * @param string $type DBAL identifier type shared by the independent owner/profile models.
     * @param int|string $id Assigned owner identifier.
     * @return void
     * @throws \Exception If generation, schema creation, reference resolution, or persistence fails.
     */
    #[DataProvider('identifierTypes')]
    public function testColdAndWarmReferencesPersistAndReload(string $type, int|string $id): void
    {
        $manager = $this->buildFixture($type);
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $entryClass = $this->generated('entities\\Entry');
        $owner = (new $ownerClass())->setId($id)->setLabel('Owner');
        $profile = (new $profileClass())->setOwner($owner)->setLabel('Profile');
        $manager->persist($owner);
        $manager->persist($profile);
        $manager->flush();
        $manager->clear();
        $this->queries->clear();

        $entry = (new $entryClass())->setProfileId($id);
        self::assertInstanceOf($profileClass, $entry->getProfile());
        self::assertInstanceOf($ownerClass, $entry->getProfile()->getOwner());
        self::assertEquals($id, $entry->getProfileId());
        self::assertSame('Profile', $entry->getProfile()->getLabel());
        self::assertSame(1, $this->selectCount(), 'A cold derived parent requires one SELECT.');
        $again = (new $entryClass())->setProfileId($id);
        self::assertSame($entry->getProfile(), $again->getProfile());
        self::assertSame($entry->getProfile(), Scope::reference($profileClass, $id));
        self::assertSame($entry->getProfile(), $manager->find($profileClass, $id));
        self::assertSame(1, $this->selectCount(), 'An initialized managed parent needs no additional SELECT.');

        $entry->setOwnerId($id);
        self::assertSame($entry->getProfile()->getOwner(), $entry->getOwner());
        self::assertSame(1, $this->selectCount(), 'Ordinary references remain lazy.');
        $manager->persist($entry);
        $manager->flush();
        $entryId = $entry->getId();
        $manager->clear();
        $loaded = $manager->find($entryClass, $entryId);
        self::assertEquals($id, $loaded->getProfileId());
        self::assertEquals($id, $loaded->getOwnerId());
        self::assertSame('Profile', $loaded->getProfile()->getLabel());
        self::assertSame('Owner', $loaded->getOwner()->getLabel());
        self::assertSame($loaded->getOwner(), $loaded->getProfile()->getOwner());

        // A different manager must own a different instance even on the same database connection.
        $fresh = $this->project->createManager($manager->getConnection());
        $resolved = Scope::reference($profileClass, $id, $fresh);
        self::assertNotSame($loaded->getProfile(), $resolved);
        self::assertSame($resolved, $fresh->find($profileClass, $id));
        self::assertSame($manager, Scope::manager(), 'Explicit injection must not change the bound scope.');
        Scope::useManager($fresh);
        self::assertSame($resolved, (new $entryClass())->setProfileId($id)->getProfile());
        self::assertTrue($fresh->getConfiguration()->isNativeLazyObjectsEnabled());
        self::assertSame([], (new Generator($this->configuration))->build(true)->changedPaths);
    }

    /** Null assignment works without bootstrap; missing derived rows fail while ordinary references stay lazy.
     * @return void
     * @throws \Exception If fixture creation or persistence fails.
     */
    public function testNullMissingRowsAndOrdinaryLazyReferences(): void
    {
        $manager = $this->buildFixture('integer');
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $entryClass = $this->generated('entities\\Entry');
        Scope::reset();
        $entry = (new $entryClass())->setProfileId(null)->setOwnerId(null);
        self::assertNull($entry->getProfile());
        self::assertNull($entry->getProfileId());
        self::assertNull(Scope::reference($profileClass, null));
        Scope::useManager($manager);
        $owner = (new $ownerClass())->setId(17)->setLabel('Owner without profile');
        $manager->persist($owner);
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        try {
            $entry->setProfileId(17);
            self::fail('An existing owner must not silently create its missing profile.');
        } catch (EntityNotFoundException) {
            self::assertNull($entry->getProfile());
            self::assertSame(1, $this->selectCount());
        }
        try {
            Scope::reference($profileClass, 999);
            self::fail('A missing owner/profile pair must fail at reference resolution.');
        } catch (EntityNotFoundException) {
            self::assertSame(2, $this->selectCount());
        }
        $this->queries->clear();
        $entry->setOwnerId(999);
        self::assertSame(999, $entry->getOwnerId());
        self::assertSame(0, $this->selectCount());
        try {
            $entry->getOwner()->getLabel();
            self::fail('Ordinary references still detect absence when initialized.');
        } catch (EntityNotFoundException) {
            self::assertSame(1, $this->selectCount());
        }
        $manager->clear();
        $entry->setOwnerId(null)->setProfileId(null);
        $manager->persist($entry);
        $manager->flush();
        $manager->clear();
        $loaded = $manager->find($entryClass, $entry->getId());
        self::assertNull($loaded->getProfileId());
        self::assertNull($loaded->getOwnerId());
        self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM reference_profile'));
    }

    /** A manually supplied missing related object must still fail the database's foreign-key constraint.
     * @return void
     * @throws \Exception If fixture creation or persistence fails.
     */
    public function testForeignKeysRemainEnforced(): void
    {
        $manager = $this->buildFixture('integer');
        $entryClass = $this->generated('entities\\Entry');
        $entry = (new $entryClass())->setOwnerId(999);
        $manager->persist($entry);
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $manager->flush();
    }

    /** Plain identifiers keep cold zero-query references and normal lazy initialization.
     * @param string $type DBAL root identifier type.
     * @param int|string $id Assigned identifier, including BIGINT numeric-string input.
     * @return void
     * @throws \Exception If fixture generation, reference initialization, or persistence fails.
     */
    #[DataProvider('identifierTypes')]
    public function testOrdinaryIdentifiersRemainLazy(string $type, int|string $id): void
    {
        $manager = $this->buildFixture($type);
        $ownerClass = $this->generated('entities\\Owner');
        $entryClass = $this->generated('entities\\Entry');
        $owner = (new $ownerClass())->setId($id)->setLabel('Owner');
        $manager->persist($owner);
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $entry = (new $entryClass())->setOwnerId($id);
        self::assertEquals($id, $entry->getOwnerId());
        self::assertSame($entry->getOwner(), Scope::reference($ownerClass, $id));
        self::assertSame(0, $this->selectCount());
        self::assertSame('Owner', $entry->getOwner()->getLabel());
        self::assertSame(1, $this->selectCount());
        self::assertSame($entry->getOwner(), $manager->find($ownerClass, $id));
        self::assertSame(1, $this->selectCount());
        $entry->setOwnerId(null);
        self::assertNull($entry->getOwnerId());
    }

    /** Existing deeper identifiers resolve and persist children; fetch joins avoid an upstream lazy-reload defect.
     * Parent rows are persisted before clearing the manager. Reference resolution must reuse those
     * existing rows rather than manufacturing missing parents.
     * @param string $type DBAL root identifier type.
     * @param int|string $id Assigned root identifier.
     * @return void
     * @throws \Exception If schema creation, supported deep resolution, or persistence fails.
     */
    #[DataProvider('identifierTypes')]
    public function testExistingDeeperIdentifiersWithFetchJoinedReload(string $type, int|string $id): void
    {
        $manager = $this->buildFixture($type);
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $detailClass = $this->generated('entities\\Detail');
        $entryClass = $this->generated('entities\\Entry');
        $query = $this->generated('query\\EntryQuery');
        $owner = (new $ownerClass())->setId($id)->setLabel('Owner');
        $profile = (new $profileClass())->setOwner($owner)->setLabel('Profile');
        $manager->persist($owner);
        $manager->persist($profile);
        $manager->flush();
        $detail = (new $detailClass())->setProfile($profile)->setLabel('Detail');
        $manager->persist($detail);
        $manager->flush();
        $manager->clear();
        $this->queries->clear();
        $entry = (new $entryClass())->setDetailId($id);
        self::assertInstanceOf($detailClass, $entry->getDetail());
        self::assertInstanceOf($profileClass, $entry->getDetail()->getProfile());
        self::assertEquals($id, $entry->getDetailId());
        self::assertSame('Detail', $entry->getDetail()->getLabel());
        self::assertSame(1, $this->selectCount(), 'This owning one-to-one chain resolves in one SELECT.');
        self::assertSame($entry->getDetail(), Scope::reference($detailClass, $id));
        self::assertSame(1, $this->selectCount());
        $manager->persist($entry);
        $manager->flush();
        $entryId = $entry->getId();
        $manager->clear();
        $loaded = $query::create()->joinDetail(true)->filterById($entryId)->requireOne();
        self::assertEquals($id, $loaded->getDetailId());
        self::assertSame('Detail', $loaded->getDetail()->getLabel());
        self::assertSame($loaded->getDetail(), Scope::reference($detailClass, $id));
        self::assertSame([], (new Generator($this->configuration))->build(true)->changedPaths);
    }

    /** A missing derived row must not erase a previously assigned association.
     * @return void
     * @throws \Exception If fixture creation, setup persistence, or reference resolution fails.
     */
    public function testFailedLookupPreservesPreviousAssociation(): void
    {
        $manager = $this->buildFixture('integer');
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $entryClass = $this->generated('entities\\Entry');
        $owner = (new $ownerClass())->setId(17)->setLabel('Owner');
        $profile = (new $profileClass())->setOwner($owner)->setLabel('Profile');
        $manager->persist($owner);
        $manager->persist($profile);
        $manager->flush();
        $entry = (new $entryClass())->setProfileId(17);
        try {
            $entry->setProfileId(999);
            self::fail('A missing derived parent must fail immediately.');
        } catch (EntityNotFoundException) {
            self::assertSame($profile, $entry->getProfile());
            self::assertSame(17, $entry->getProfileId());
        }
        $entry->setProfileId(null);
        self::assertNull($entry->getProfile());
        self::assertNull($entry->getProfileId());
    }

    /** Hydrated identifier proxies are reused without forcing initialization or changing identity.
     * @return void
     * @throws \Exception If fixture setup, hydration, or lazy initialization fails.
     */
    public function testWarmHydratedDerivedProxyIsReused(): void
    {
        $manager = $this->buildFixture('integer');
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $entryClass = $this->generated('entities\\Entry');
        $owner = (new $ownerClass())->setId(17)->setLabel('Owner');
        $profile = (new $profileClass())->setOwner($owner)->setLabel('Profile');
        $entry = (new $entryClass())->setProfile($profile);
        $manager->persist($owner);
        $manager->persist($profile);
        $manager->persist($entry);
        $manager->flush();
        $entryId = $entry->getId();
        $manager->clear();
        $loaded = $manager->find($entryClass, $entryId);
        $proxy = $loaded->getProfile();
        self::assertTrue((new \ReflectionClass($profileClass))->isUninitializedLazyObject($proxy));
        $this->queries->clear();
        self::assertSame($proxy, Scope::reference($profileClass, 17));
        self::assertSame($proxy, (new $entryClass())->setProfileId(17)->getProfile());
        self::assertSame(0, $this->selectCount());
        self::assertSame('Profile', $proxy->getLabel());
        self::assertSame(1, $this->selectCount());
    }

    /** Identity-map hits do not revalidate rows; a previously hydrated missing proxy fails on initialization.
     * @return void
     * @throws \Exception If fixture setup, deletion, or hydration fails.
     */
    public function testPreviouslyHydratedMissingProxyRetainsDoctrineSemantics(): void
    {
        $manager = $this->buildFixture('integer');
        $ownerClass = $this->generated('entities\\Owner');
        $profileClass = $this->generated('entities\\Profile');
        $entryClass = $this->generated('entities\\Entry');
        $owner = (new $ownerClass())->setId(17)->setLabel('Owner');
        $profile = (new $profileClass())->setOwner($owner)->setLabel('Profile');
        $entry = (new $entryClass())->setProfile($profile);
        $manager->persist($owner);
        $manager->persist($profile);
        $manager->persist($entry);
        $manager->flush();
        $entryId = $entry->getId();
        $manager->clear();
        $proxy = $manager->find($entryClass, $entryId)->getProfile();
        // Delete dependent rows first so database foreign keys stay enabled. The manager still
        // holds the old reference, as it would after an external transaction deleted those rows.
        $manager->getConnection()->executeStatement('DELETE FROM reference_entry WHERE id = ?', [$entryId]);
        $manager->getConnection()->executeStatement('DELETE FROM reference_profile WHERE owner_id = ?', [17]);
        $this->queries->clear();
        self::assertSame($proxy, Scope::reference($profileClass, 17));
        self::assertSame(0, $this->selectCount());
        $this->expectException(EntityNotFoundException::class);
        $proxy->getLabel();
    }

    /** Reference resolution respects the existing open-manager boundary and permits a bootstrap-free null.
     * @return void
     * @throws \Exception If fixture setup or metadata loading fails.
     */
    public function testMissingAndClosedManagerBoundaries(): void
    {
        $manager = $this->buildFixture('integer');
        $profileClass = $this->generated('entities\\Profile');
        Scope::reset();
        try {
            Scope::reference($profileClass, 17);
            self::fail('A non-null reference requires an explicitly bound or injected open manager.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('Bind an open entity manager', $exception->getMessage());
        }
        $manager->close();
        self::assertNull(Scope::reference($profileClass, null, $manager));
        $this->expectException(\LogicException::class);
        Scope::reference($profileClass, 17, $manager);
    }

    /** Define standard XML without importing any application models and attach SQL observation at DBAL's boundary.
     * @param string $type DBAL type of the root identifier.
     * @return EntityManagerInterface Fresh manager with an empty, independently owned schema.
     * @throws \Exception If XML generation, metadata loading, or schema creation fails.
     */
    protected function buildFixture(string $type): EntityManagerInterface
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $definitions = [
            'Owner' => '<id name="id" column="id" type="'.$type.'" length="80"/><field name="label" type="string" length="80"/>',
            'Profile' => '<id name="owner" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="false"/></one-to-one>',
            'Detail' => '<id name="profile" association-key="true"/><field name="label" type="string" length="80"/>'
                .'<one-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'"><join-column name="profile_id" referenced-column-name="owner_id" nullable="false"/></one-to-one>',
            'Entry' => '<id name="id" type="integer"><generator strategy="IDENTITY"/></id>'
                .'<many-to-one field="owner" target-entity="'.$this->generated('entities\\Owner').'"><join-column name="owner_id" referenced-column-name="id" nullable="true"/></many-to-one>'
                .'<many-to-one field="profile" target-entity="'.$this->generated('entities\\Profile').'"><join-column name="profile_id" referenced-column-name="owner_id" nullable="true"/></many-to-one>'
                .'<many-to-one field="detail" target-entity="'.$this->generated('entities\\Detail').'"><join-column name="detail_id" referenced-column-name="profile_id" nullable="true"/></many-to-one>',
        ];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $model => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $model, 'reference_'.strtolower($model), $content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$model)).'.dcm.xml', $xml);
        }
        (new Generator($this->configuration))->build();
        $this->queries = new TestHandler();
        $dbal = new DbalConfiguration();
        $dbal->setMiddlewares([new Middleware(new Logger('reference-test', [$this->queries]))]);
        $connection = DriverManager::getConnection($this->configuration->connection, $dbal);
        $this->project->useManager($this->project->createManager($connection));
        return $this->createSchema();
    }

    /** Count actual SELECT statements without depending on ORM aliases or generated SQL formatting.
     * @return int Number of SELECT statements since the test last cleared its SQL records.
     */
    private function selectCount(): int
    {
        $count = 0;
        foreach ($this->queries->getRecords() as $record) {
            if (isset($record->context['sql']) && str_starts_with(strtoupper(ltrim($record->context['sql'])), 'SELECT')) { $count++; }
        }
        return $count;
    }
}
