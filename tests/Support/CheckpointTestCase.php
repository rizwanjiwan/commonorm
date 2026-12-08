<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use rizwanjiwan\commonorm\EntityInterface;
use rizwanjiwan\commonorm\Generation\Generator;
use Tests\PackageTestCase;

/** Shared generated models and independently chosen rows for query and manager lifecycle tests. */
abstract class CheckpointTestCase extends PackageTestCase
{
    /** Generate two small mapped models and seed independently specified checkpoint combinations.
     * @return void
     * @throws \Exception If mapping, generation, fixture creation, or persistence fails.
     */
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $namespace = $this->configuration->namespace;
        $checkpoint = <<<'XML'
<doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">
  <entity name="NAMESPACE\entities\Checkpoint" table="checkpoints" repository-class="NAMESPACE\repositories\CheckpointRepository">
    <id name="id" type="integer"><generator strategy="IDENTITY"/></id>
    <field name="status" type="string" length="80"/>
    <field name="updated" type="commonorm_timestamp"/>
  </entity>
</doctrine-mapping>
XML;
        $workItem = <<<'XML'
<doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">
  <entity name="NAMESPACE\entities\WorkItem" table="work_items" repository-class="NAMESPACE\repositories\WorkItemRepository">
    <id name="id" type="integer"><generator strategy="IDENTITY"/></id>
    <field name="name" type="string" length="80"/>
    <field name="tenantId" column="tenant_id" type="integer"/>
    <many-to-one field="primaryCheckpoint" target-entity="NAMESPACE\entities\Checkpoint">
      <join-column name="primary_checkpoint_id" referenced-column-name="id" nullable="true"/>
    </many-to-one>
    <many-to-one field="secondaryCheckpoint" target-entity="NAMESPACE\entities\Checkpoint">
      <join-column name="secondary_checkpoint_id" referenced-column-name="id" nullable="true"/>
    </many-to-one>
  </entity>
</doctrine-mapping>
XML;
        foreach (['Checkpoint' => $checkpoint, 'WorkItem' => $workItem] as $name => $xml) {
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $namespace).'.entities.'.$name.'.dcm.xml', str_replace('NAMESPACE', $namespace, $xml));
        }
        (new Generator($this->configuration))->build();
        $source = file_get_contents(dirname(__DIR__).'/Fixtures/queries/WorkItemQuery.php.tpl');
        file_put_contents($this->configuration->sourceDirectory.'/query/WorkItemQuery.php', str_replace('NAMESPACE', $namespace, $source));
        $this->createSchema();
        $waitingOld = $this->checkpoint('Waiting', new DateTimeImmutable('2026-01-01 12:00:00'));
        $doneOld = $this->checkpoint('Done', new DateTimeImmutable('2026-01-01 12:00:00'));
        $waitingNew = $this->checkpoint('Waiting', new DateTimeImmutable('2026-01-03 12:00:00'));
        $doneNew = $this->checkpoint('Done', new DateTimeImmutable('2026-01-03 12:00:00'));
        $this->workItem('primary-match', 1, $waitingOld, $doneNew);
        $this->workItem('secondary-match', 1, $doneOld, $waitingOld);
        $this->workItem('fresh', 1, $waitingNew, $doneOld);
        $this->workItem('complete', 1, $doneOld, $doneNew);
        $this->workItem('other-tenant', 2, $waitingOld, $waitingOld);
        $this->workItem('missing', 1, null, null);
    }

    /** Persist one checkpoint with its explicitly supplied status and immutable edit timestamp.
     * @param string $status Stored status label.
     * @param DateTimeImmutable $updated Last edit time.
     * @return EntityInterface Persisted generated checkpoint entity.
     * @throws \Exception If persistence fails.
     */
    protected function checkpoint(string $status, DateTimeImmutable $updated): EntityInterface
    {
        $class = $this->generated('entities\\Checkpoint');
        $model = (new $class())->setStatus($status)->setUpdated($updated);
        $class::getRepository()->save($model);
        return $model;
    }

    /** Persist a work item whose two independent checkpoint facts determine its expected matches.
     * @param string $name Distinct expected-result label.
     * @param int $tenantId Owning tenant for outer AND restrictions.
     * @param EntityInterface|null $primary Primary checkpoint, or an absent association.
     * @param EntityInterface|null $secondary Secondary checkpoint, or an absent association.
     * @return void
     * @throws \Exception If association assignment or persistence fails.
     */
    protected function workItem(string $name, int $tenantId, ?EntityInterface $primary, ?EntityInterface $secondary): void
    {
        $class = $this->generated('entities\\WorkItem');
        $model = (new $class())->setName($name)->setTenantId($tenantId)->setPrimaryCheckpoint($primary)->setSecondaryCheckpoint($secondary);
        $class::getRepository()->save($model);
    }

    /** Compare independently expected names rather than generated DQL source strings.
     * @param list<object> $models Fetched generated work items.
     * @return list<string> Names in query order.
     */
    protected function names(array $models): array
    {
        $names = [];
        foreach ($models as $model) { $names[] = $model->getName(); }
        return $names;
    }
}
