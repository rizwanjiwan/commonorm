<?php

declare(strict_types=1);

/**
 * Separate-request probe for runtime-cache tests and benchmarks. Arguments are the package autoloader,
 * project root, namespace, mapping directory, shared temporary root, environment, and metadata flag.
 * Optional arguments select a benchmark baseline factory and the conflict/direct-factory test mode.
 * Emits a JSON serialization payload containing timings and observable runtime/cache behavior.
 * Failures retain their exception class/message on stderr and return a nonzero exit status.
 */
require $argv[1];

use Doctrine\DBAL\Types\Type;
use Doctrine\Persistence\Mapping\Driver\FileDriver;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Mapping\MappingReader;
use rizwanjiwan\commonorm\Mapping\Xml;
use rizwanjiwan\commonorm\Runtime\Project;

try {
    // An optional baseline factory is loaded only by the benchmark harness, before project bootstrap.
    if (($argv[8] ?? '') !== '') { require $argv[8]; }
    if (($argv[9] ?? '') === 'conflict') {
        \rizwanjiwan\commonorm\Types\TypeRegistry::registerEnum('enum_'.str_replace('\\', '_', $argv[3]).'_Item', ['other', 'labels']);
    }
    $configuration = new Configuration($argv[2], $argv[3], mappingDirectory: $argv[4], temporaryDirectory: $argv[5], environment: $argv[6]);
    $usageBefore = getrusage();
    $start = hrtime(true);
    $manager = ($argv[9] ?? '') === 'factory'
        ? (new \rizwanjiwan\commonorm\Runtime\EntityManagerFactory($configuration))->create()
        : (new Project($configuration->root, $configuration))->getDefaultManager();
    $elapsed = (hrtime(true) - $start) / 1000000;
    $usageAfter = getrusage();
    $cpu = ($usageAfter['ru_utime.tv_sec'] - $usageBefore['ru_utime.tv_sec'] + $usageAfter['ru_stime.tv_sec'] - $usageBefore['ru_stime.tv_sec']) * 1000
        + ($usageAfter['ru_utime.tv_usec'] - $usageBefore['ru_utime.tv_usec'] + $usageAfter['ru_stime.tv_usec'] - $usageBefore['ru_stime.tv_usec']) / 1000;
    $fields = [];
    $tables = [];
    $enums = [];
    $filter = $manager->getConnection()->getConfiguration()->getSchemaAssetsFilter();
    if ($argv[7] === 'metadata') {
        foreach (glob($configuration->mappingDirectory.'/*.dcm.xml') as $path) {
            $class = str_replace('.', '\\', basename($path, '.dcm.xml'));
            $metadata = $manager->getClassMetadata($class);
            $tables[$metadata->getTableName()] = $filter($metadata->getTableName());
            foreach ($metadata->fieldMappings as $field) {
                $fields[$class.'::'.$field->fieldName] = $field->length;
                $type = Type::getType($field->type);
                if ($type instanceof \rizwanjiwan\commonorm\Types\OrdinalEnumType) {
                    $enums[$field->type] = [$type->getLabels(), $type->convertToDatabaseValue($type->getLabels()[1], $manager->getConnection()->getDatabasePlatform())];
                }
            }
        }
    }
    // A null driver cache proves that even explicit metadata requests avoided Doctrine XML loading.
    $driverCache = new ReflectionProperty(FileDriver::class, 'classCache');
    echo json_encode(['reader_loaded' => class_exists(MappingReader::class, false),
        'xml_loaded' => class_exists(Xml::class, false),
        'doctrine_xml_loaded' => $driverCache->getValue($manager->getConfiguration()->getMetadataDriverImpl()) !== null,
        'fields' => $fields, 'tables' => $tables, 'enums' => $enums,
        'unrelated_owned' => $filter('unrelated_table'), 'other_owned' => $filter('other_items'),
        'migration_owned' => $filter(\rizwanjiwan\commonorm\Migration\ConfigurationLoader::VERSION_TABLE),
        'elapsed_ms' => $elapsed, 'cpu_ms' => $cpu, 'php' => PHP_VERSION,
        'opcache_cli' => ini_get('opcache.enable_cli'), 'jit' => ini_get('opcache.jit'),
        'opcache_active' => function_exists('opcache_get_status') && opcache_get_status(false) !== false,
        'opcache_file_cache' => ini_get('opcache.file_cache'),
        'validate_timestamps' => ini_get('opcache.validate_timestamps'), 'revalidate_freq' => ini_get('opcache.revalidate_freq')], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage());
    exit(1);
}
