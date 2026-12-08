<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Migration;

use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Generator\Generator as NativeGenerator;
use LogicException;

/** Adds collision protection and complete generated method documentation to Doctrine's file generator. */
class Generator extends NativeGenerator
{
    private readonly Configuration $configuration;

    /** Reuse native templates, directory handling, and SQL insertion.
     * @param Configuration $configuration Native migration configuration.
     * @return void
     */
    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
        parent::__construct($configuration);
    }

    /** Generate a new native migration without overwriting an existing version of the same timestamp.
     * @param string $fqcn Fully qualified migration class name.
     * @param string|null $up Generated forward SQL source.
     * @param string|null $down Generated reverse SQL source.
     * @return string New migration file path.
     * @throws LogicException If a version with that name already exists.
     * @throws \Exception If native generation or file writing fails.
     */
    public function generateMigration(string $fqcn, ?string $up = null, ?string $down = null): string
    {
        $position = strrpos($fqcn, '\\');
        if ($position === false) { throw new LogicException('Migration classes require a namespace.'); }
        $namespace = substr($fqcn, 0, $position);
        $directory = $this->configuration->getMigrationDirectories()[$namespace] ?? null;
        if ($directory !== null && is_file($directory.'/'.substr($fqcn, $position + 1).'.php')) {
            throw new LogicException('A migration with this timestamp already exists; generate the next version after the clock advances.');
        }
        $path = parent::generateMigration($fqcn, $up, $down);
        $source = file_get_contents($path);
        $source = str_replace('    public function isTransactional(): bool', "    /** MySQL DDL commits implicitly; do not wrap this SQL version in a transaction.\n     * @return bool False for generated MySQL SQL migrations.\n     */\n    public function isTransactional(): bool", $source);
        if (file_put_contents($path, $source) === false) { throw new LogicException('Cannot finish migration documentation for '.$path.'.'); }
        return $path;
    }
}
