<?php

declare(strict_types=1);

namespace Tests;

use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Import\PropelImporter;
use rizwanjiwan\commonorm\Types\TypeRegistry;

/** Exercises failure boundaries that protect handwritten source and stored enum definitions. */
class GenerationContractTest extends PackageTestCase
{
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
