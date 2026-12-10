<?php

declare(strict_types=1);

namespace Tests;

use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Types\TypeRegistry;

/** Exercises failure boundaries that protect handwritten source and stored enum definitions. */
class GenerationContractTest extends PackageTestCase
{
    /** Unowned owning-scope destinations receive the same preflight protection as other generated files.
     * @return void
     * @throws \Exception If independent fixture import or setup fails.
     */
    public function testUnownedRelatedQueryStopsBuildBeforeWrites(): void
    {
        (new PropelImporter($this->configuration))->import(__DIR__.'/Fixtures/propel/reference.schema.xml', $this->configuration);
        $directory = $this->configuration->sourceDirectory.'/query/related';
        mkdir($directory, 0775, true);
        $path = $directory.'/UserRelatedQuery.php';
        file_put_contents($path, '<?php /* application relationship source */');
        try { (new Generator($this->configuration))->build(); self::fail('An unowned related destination must be preserved.'); }
        catch (\RuntimeException $exception) { self::assertStringContainsString('unowned', $exception->getMessage()); }
        self::assertSame('<?php /* application relationship source */', file_get_contents($path));
        self::assertDirectoryDoesNotExist($this->configuration->sourceDirectory.'/entities');
    }

    /** Owning role names take precedence; an ambiguous inverse self-relation receives an explicit Via suffix.
     * @return void
     * @throws \Exception If independent mapping setup or deterministic generation fails.
     */
    public function testOwningAndInverseSelfScopesHaveUnambiguousNames(): void
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        $content = '<id name="id" type="integer"/><many-to-one field="user" target-entity="'.$this->generated('entities\\User')
            .'"><join-column name="user_id" referenced-column-name="id" nullable="true"/></many-to-one>';
        $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, 'User', 'scope_user', $content], $template);
        file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\User')).'.dcm.xml', $xml);
        (new Generator($this->configuration))->build();
        $source = file_get_contents($this->configuration->sourceDirectory.'/query/base/UserQueryBase.php');
        self::assertStringContainsString('function useUserQuery(', $source);
        self::assertStringContainsString('function useUserViaUserQuery(', $source);
        self::assertSame([], (new Generator($this->configuration))->build(true)->changedPaths);
    }

    /** An application-owned aggregate destination must stop the build before any generated replacement.
     * @return void
     * @throws \Exception If independent fixture import or setup fails.
     */
    public function testUnownedAggregateQueryStopsBuildBeforeWrites(): void
    {
        (new PropelImporter($this->configuration))->import(__DIR__.'/Fixtures/propel/reference.schema.xml', $this->configuration);
        $directory = $this->configuration->sourceDirectory.'/query/aggregate';
        mkdir($directory, 0775, true);
        $path = $directory.'/UserAggregateQuery.php';
        file_put_contents($path, '<?php /* application report */');
        try { (new Generator($this->configuration))->build(); self::fail('An unowned aggregate destination must be preserved.'); }
        catch (\RuntimeException $exception) { self::assertStringContainsString('unowned', $exception->getMessage()); }
        self::assertSame('<?php /* application report */', file_get_contents($path));
        self::assertDirectoryDoesNotExist($this->configuration->sourceDirectory.'/entities');
    }

    /** A numeric rows column would overwrite inherited countRows(); rejection must precede writes.
     * @return void
     * @throws \Exception If independent mapping setup fails.
     */
    public function testAggregateMethodCollisionStopsBuildBeforeWrites(): void
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, 'Report', 'report',
            '<id name="id" type="integer"/><field name="rows" type="integer"/>'], $template);
        file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\Report')).'.dcm.xml', $xml);
        try { (new Generator($this->configuration))->build(); self::fail('Conflicting aggregate methods must not be emitted.'); }
        catch (\InvalidArgumentException $exception) { self::assertStringContainsString('Aggregate query method collision', $exception->getMessage()); }
        self::assertDirectoryDoesNotExist($this->configuration->sourceDirectory);
    }

    /** Ambiguous relationship suffixes must not collide with another child model's short name.
     * @return void
     * @throws \Exception If independent mapping setup fails.
     */
    public function testChildMethodNameCollisionStopsBuildBeforeWrites(): void
    {
        mkdir($this->configuration->mappingDirectory, 0775, true);
        $file = $this->generated('entities\\File');
        $association = '<many-to-one field="file" target-entity="'.$file.'"><join-column name="file_id" referenced-column-name="id"/></many-to-one>';
        $other = '<many-to-one field="otherFile" target-entity="'.$file.'"><join-column name="other_file_id" referenced-column-name="id"/></many-to-one>';
        $definitions = ['File' => '', 'Communication' => $association.$other, 'CommunicationViaFile' => $association];
        $template = file_get_contents(__DIR__.'/Fixtures/references/entity.xml.tpl');
        foreach ($definitions as $name => $content) {
            $xml = str_replace(['NAMESPACE', 'MODEL', 'TABLE', 'CONTENT'], [$this->configuration->namespace, $name, strtolower($name), '<id name="id" type="integer"/>'.$content], $template);
            file_put_contents($this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->generated('entities\\'.$name)).'.dcm.xml', $xml);
        }
        try { (new Generator($this->configuration))->build(); self::fail('Conflicting child entry points must not be emitted.'); }
        catch (\InvalidArgumentException $exception) { self::assertStringContainsString('Child query method collision', $exception->getMessage()); }
        self::assertDirectoryDoesNotExist($this->configuration->sourceDirectory);
    }

    /** The new generated child directory receives the same ownership protection as existing bases.
     * @return void
     * @throws \Exception If fixture setup fails.
     */
    public function testUnownedChildQueryStopsBuildBeforeWrites(): void
    {
        (new PropelImporter($this->configuration))->import(__DIR__.'/Fixtures/propel/reference.schema.xml', $this->configuration);
        $directory = $this->configuration->sourceDirectory.'/query/child';
        mkdir($directory, 0775, true);
        $path = $directory.'/UserChildQuery.php';
        file_put_contents($path, '<?php /* application source */');
        try { (new Generator($this->configuration))->build(); self::fail('An unowned child destination must be preserved.'); }
        catch (\RuntimeException $exception) { self::assertStringContainsString('unowned', $exception->getMessage()); }
        self::assertSame('<?php /* application source */', file_get_contents($path));
        self::assertDirectoryDoesNotExist($this->configuration->sourceDirectory.'/entities');
    }

    /** An unowned base destination must stop the build before other generated files are written.
     * @return void
     * @throws \Exception If fixture setup fails.
     */
    public function testUnownedBaseFileStopsBuildBeforeWrites(): void
    {
        (new PropelImporter($this->configuration))->import(__DIR__.'/Fixtures/propel/reference.schema.xml', $this->configuration);
        $directory = $this->configuration->sourceDirectory.'/entities/base';
        mkdir($directory, 0775, true);
        $path = $directory.'/UserBase.php';
        file_put_contents($path, '<?php /* handwritten source */');
        try {
            (new Generator($this->configuration))->build();
            self::fail('A handwritten base destination must not be replaced.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('unowned', $exception->getMessage());
        }
        self::assertSame('<?php /* handwritten source */', file_get_contents($path));
        self::assertFileDoesNotExist($directory.'/ActivityStreamBase.php');
    }

    /** Registering the same enum definition twice is safe, but changing its order is rejected.
     * @return void
     */
    public function testConflictingEnumOrderIsRejected(): void
    {
        $name = 'commonorm_test_'.bin2hex(random_bytes(5));
        TypeRegistry::registerEnum($name, ['First', 'Second']);
        TypeRegistry::registerEnum($name, ['First', 'Second']);
        $this->expectException(\LogicException::class);
        TypeRegistry::registerEnum($name, ['Second', 'First']);
    }

    /** Native migration generation must never replace an existing version file.
     * @return void
     */
    public function testMigrationTimestampCollisionPreservesExistingFile(): void
    {
        $configuration = new \Doctrine\Migrations\Configuration\Configuration();
        mkdir($this->configuration->migrationDirectory, 0775, true);
        $namespace = $this->configuration->namespace.'\\migrations';
        $configuration->addMigrationsDirectory($namespace, $this->configuration->migrationDirectory);
        $generator = new \rizwanjiwan\commonorm\Migration\Generator($configuration);
        $class = $namespace.'\\Version20260101000000';
        $path = $generator->generateMigration($class);
        $original = file_get_contents($path);
        try {
            $generator->generateMigration($class, '$this->addSql("DROP TABLE users");');
            self::fail('Migration generation must reject an existing version.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('already exists', $exception->getMessage());
        }
        self::assertSame($original, file_get_contents($path));
    }
}
