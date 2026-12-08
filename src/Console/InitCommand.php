<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Console;

use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Files;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Creates or completes commonpub configuration before a project database or generated model exists. */
class InitCommand extends Command
{
    private readonly string $root;

    /** Retain the destination project root.
     * @param string $root Absolute consuming-project root.
     * @return void
     */
    public function __construct(string $root) { $this->root = $root; parent::__construct('init'); }

    /** Declare standard Symfony options.
     * @return void
     */
    protected function configure(): void
    {
        $this->setDescription('Create shared commonpub configuration; add missing settings while preserving existing values.')
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Generated PHP namespace when not already configured', Configuration::DEFAULT_NAMESPACE);
    }

    /** Create an example and local commonpub config, preserving existing credentials and application keys.
     * Only key names are inspected when completing a file; commonpub remains the runtime value parser.
     * Environment-only mode creates an example and directories without creating an active config file.
     * @param InputInterface $input Parsed Symfony input.
     * @param OutputInterface $output Console output.
     * @return int Symfony success code.
     * @throws \Exception If configuration or file creation fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $namespace = (string) $input->getOption('namespace');
        $configuration = new Configuration($this->root, $namespace);
        $path = $configuration->root.'/'.Configuration::FILE_NAME;
        if (is_dir($path)) { throw new RuntimeException('config is a directory. Move existing Doctrine mappings to schema/ before using the shared config file.'); }
        $template = file_get_contents(dirname(__DIR__, 2).'/resources/config.example.tpl');
        if ($template === false) { throw new RuntimeException('Cannot read the commonpub configuration template.'); }
        $example = strtr($template, ['<namespace>' => $namespace,
            '<log-file>' => Configuration::commonPath($configuration->root.'/logs/commonorm.log'),
            '<tmp-directory>' => Configuration::commonPath($configuration->temporaryDirectory)]);
        Files::write($configuration->root.'/'.Configuration::EXAMPLE_FILE_NAME, $example);
        if (is_file($path)) {
            $original = file_get_contents($path);
            if ($original === false) { throw new RuntimeException('Cannot read the existing config file.'); }
            $keys = [];
            foreach (explode("\n", $original) as $line) {
                $line = trim($line);
                if ($line !== '' && !str_starts_with($line, '#')) {
                    $parts = explode('=', $line, 2);
                    if (count($parts) === 2) { $keys[trim($parts[0])] = true; }
                }
            }
            $missing = [];
            foreach (explode("\n", $example) as $line) {
                $line = trim($line);
                if ($line !== '' && !str_starts_with($line, '#')) {
                    $parts = explode('=', $line, 2);
                    if (!isset($keys[$parts[0]])) {
                        // Existing commonpub MySQL applications already declare DB_DATABASE, but
                        // predate commonorm's explicit driver setting. Preserve that database choice.
                        $missing[] = $parts[0] === 'DB_DRIVER' && isset($keys['DB_DATABASE']) ? 'DB_DRIVER=pdo_mysql' : $line;
                    }
                }
            }
            if ($missing !== []) {
                $addition = "\n# Added commonorm defaults; existing values above were preserved.\n".implode("\n", $missing)."\n";
                if (file_put_contents($path, $addition, FILE_APPEND) !== strlen($addition)) { throw new RuntimeException('Cannot append missing commonorm settings.'); }
            }
            // Initializing a project must not connect even to a configured logging database.
            $configuration = Configuration::fromCommonConfig($configuration->root, new NullLogger());
        } elseif (getenv('CONFIG_ENV') === 'true') {
            $configuration = Configuration::fromCommonConfig($configuration->root, new NullLogger());
        } else {
            Files::write($path, $example);
        }
        foreach ([$configuration->sourceDirectory, $configuration->mappingDirectory, $configuration->migrationDirectory, $configuration->fixtureDirectory,
            $configuration->root.'/var', $configuration->root.'/logs', $configuration->temporaryDirectory] as $directory) {
            Files::write($directory.'/.gitkeep', '');
        }
        $output->writeln('Project initialized for '.$configuration->namespace.'. Settings use commonpub config; add Doctrine XML mappings in '.$configuration->mappingDirectory.', then run commonorm build.');
        return Command::SUCCESS;
    }
}
