<?php

declare(strict_types=1);

/**
 * Benchmark initialization with copied mappings and generated classes in a disposable project.
 * Usage: php benchmark.php MAPPING_DIRECTORY NAMESPACE [RUNS=20] [BASELINE_FACTORY] [OPCACHE_CLI=0]
 * Reads the supplied mappings without changing them or loading their application configuration.
 * Each sample is a separate PHP process. Timings cover getDefaultManager(), excluding PHP startup,
 * autoloader/configuration loading, and explicit metadata reads performed after the timed interval.
 * Output is JSON suitable for retaining with a benchmark report. No application database is used.
 */
require dirname(__DIR__, 3).'/vendor/autoload.php';

use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\MappingManifest;

/** Remove only this benchmark's uniquely allocated temporary tree, including interrupted cache writes.
 * @param string $directory Owned temporary directory.
 * @return void
 */
function removeBenchmarkDirectory(string $directory): void
{
    if (is_dir($directory)) {
        foreach (new DirectoryIterator($directory) as $entry) {
            if (!$entry->isDot()) {
                if ($entry->isDir() && !$entry->isLink()) { removeBenchmarkDirectory($entry->getPathname()); }
                else { unlink($entry->getPathname()); }
            }
        }
        rmdir($directory);
    }
}

$root = sys_get_temp_dir().'/commonorm-runtime-benchmark-'.bin2hex(random_bytes(8));
mkdir($root.'/schema', 0775, true);
try {
    $paths = glob($argv[1].'/*.dcm.xml');
    foreach ($paths as $path) { copy($path, $root.'/schema/'.basename($path)); }
    $configuration = new Configuration($root, $argv[2]);
    (new Generator($configuration))->build();
    $manifestPath = (new MappingManifest($configuration))->path();
    $manifestContents = file_get_contents($manifestPath);
    $runs = (int) ($argv[3] ?? 20);
    if ($runs < 1) { throw new InvalidArgumentException('RUNS must be positive.'); }
    $baseline = $argv[4] ?? '';
    $opcache = $argv[5] ?? '0';
    $results = [];
    $modes = $baseline === '' ? ['content_warm', 'cold', 'warm'] : ['baseline_warm', 'content_warm', 'cold', 'warm'];
    foreach ($modes as $mode) {
        // Compare identical generated projects with and without the portable manifest. Each mode
        // owns its metadata cache; toggling this fixture file never changes the supplied project.
        if ($mode === 'content_warm') { unlink($manifestPath); }
        else { file_put_contents($manifestPath, $manifestContents); }
        $samples = [];
        // Baseline and new warm cases each have one unmeasured priming request. Cold cases
        // use a distinct empty cache directory per process; the OS filesystem cache is not flushed.
        $count = $mode === 'cold' ? $runs : $runs + 1;
        for ($index = 0; $index < $count; $index++) {
            $cacheDirectory = $root.'/cache-'.$mode.($mode === 'cold' ? '-'.$index : '');
            $command = [PHP_BINARY, '-d', 'opcache.enable_cli='.$opcache, '-d', 'opcache.jit=disable',
                __DIR__.'/probe.php', dirname(__DIR__, 3).'/vendor/autoload.php', $root,
                $configuration->namespace, 'schema', $cacheDirectory, 'prod', 'metadata',
                $mode === 'baseline_warm' ? $baseline : ''];
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || $error !== '') { throw new RuntimeException($error); }
            $sample = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            if ($mode === 'cold' || $index > 0) { $samples[] = $sample; }
        }
        $cpu = 0.0;
        $elapsed = 0.0;
        $readerLoads = 0;
        $xmlLoads = 0;
        $doctrineLoads = 0;
        foreach ($samples as $sample) {
            $cpu += $sample['cpu_ms'];
            $elapsed += $sample['elapsed_ms'];
            $readerLoads += (int) $sample['reader_loaded'];
            $xmlLoads += (int) $sample['xml_loaded'];
            $doctrineLoads += (int) $sample['doctrine_xml_loaded'];
        }
        $results[$mode] = ['runs' => $runs, 'mean_cpu_ms' => $cpu / $runs, 'mean_elapsed_ms' => $elapsed / $runs,
            'reader_loads' => $readerLoads, 'xml_loads' => $xmlLoads, 'doctrine_xml_loads' => $doctrineLoads];
    }
    echo json_encode(['php' => PHP_VERSION, 'mapping_files' => count($paths), 'opcache_cli' => $opcache,
        'jit' => 'disable', 'opcache_active' => $sample['opcache_active'],
        'opcache_file_cache' => $sample['opcache_file_cache'], 'validate_timestamps' => $sample['validate_timestamps'],
        'revalidate_freq' => $sample['revalidate_freq'], 'results' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} finally {
    removeBenchmarkDirectory($root);
}
