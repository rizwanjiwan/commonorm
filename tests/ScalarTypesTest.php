<?php

declare(strict_types=1);

namespace Tests;

use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Import\PropelImporter;

/** Checks common additional Propel scalar definitions without depending on the reference application's models. */
class ScalarTypesTest extends PackageTestCase
{
    /** Preserve fixed strings, decimal precision/scale, and false boolean defaults through standard XML.
     * @return void
     * @throws \Exception If import, generation, mapping, or persistence fails.
     */
    public function testFixedStringsDecimalAndBooleanDefaults(): void
    {
        $path = $this->configuration->root.'/types.xml';
        file_put_contents($path, <<<'XML'
<database name="default">
  <table name="samples" phpName="Sample">
    <column name="id" type="INTEGER" primaryKey="true" autoIncrement="true" required="true"/>
    <column name="code" type="CHAR" size="4" required="true"/>
    <column name="amount" type="DECIMAL" size="10" scale="2" required="true"/>
    <column name="enabled" type="BOOLEAN" default="false" required="true"/>
  </table>
</database>
XML);
        (new PropelImporter($this->configuration))->import($path, $this->configuration);
        (new Generator($this->configuration))->build();
        $manager = $this->createSchema();
        $class = $this->generated('entities\\Sample');
        $metadata = $manager->getClassMetadata($class);
        self::assertTrue($metadata->getFieldMapping('code')->options['fixed']);
        self::assertSame(10, $metadata->getFieldMapping('amount')->precision);
        self::assertSame(2, $metadata->getFieldMapping('amount')->scale);
        $model = (new $class())->setCode('ABCD')->setAmount('12.50');
        self::assertFalse($model->getEnabled());
        $class::getRepository($manager)->save($model);
        $manager->clear();
        $loaded = $class::getRepository($manager)->query()->requireOne();
        self::assertFalse($loaded->getEnabled());
        self::assertSame('ABCD', $loaded->getCode());
    }
}
