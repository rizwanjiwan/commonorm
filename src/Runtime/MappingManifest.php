<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm\Runtime;

use Composer\InstalledVersions;
use Doctrine\ORM\Mapping\Driver\XmlDriver;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Generation\Files;
use rizwanjiwan\commonorm\Mapping\Model;
use rizwanjiwan\commonorm\Types\OrdinalEnumType;

/** Builds and reads the portable mapping summary shipped with an immutable application release.
 * Build and deployment checks read mapping bytes. Production reads only this JSON artifact and
 * Composer's installed identities; it deliberately trusts deployment to check XML freshness.
 * Doctrine metadata remains in its normal host-local cache, separate from this tracked file.
 */
final class MappingManifest
{
    /** Generated artifact beside the generated classes, independent of the runtime temporary root. */
    public const string FILE_NAME = 'commonorm-mappings.json';
    /** Bump when extraction, validation, or the portable payload contract changes. */
    private const string FORMAT_VERSION = '1';

    private readonly Configuration $configuration;
    private LoggerInterface $log;

    /** Retain typed project settings without loading mappings, generated classes, or a database.
     * @param Configuration $configuration Project owning the generated artifact.
     * @return void
     */
    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
        $this->log = $configuration->logger;
    }

    /** Locate the artifact using the project's existing generated-source directory setting.
     * @return string Absolute generated JSON path.
     */
    public function path(): string { return $this->configuration->sourceDirectory.'/'.self::FILE_NAME; }

    /** Hash release inputs using relative filenames so an identical release can move between hosts.
     * This is used only by generation and explicit freshness checks, never by the production fast path.
     * @return string SHA-256 of configuration identity, dependency identities, XML catalog, and XSD bytes.
     * @throws InvalidArgumentException If the catalog is empty or a mapping/schema file is unreadable.
     * @throws \OutOfBoundsException If Composer cannot identify a required package.
     */
    public function fingerprint(): string
    {
        $paths = glob($this->configuration->mappingDirectory.'/*.dcm.xml');
        if ($paths === false || $paths === []) {
            throw new InvalidArgumentException('No Doctrine .dcm.xml mappings found in '.$this->configuration->mappingDirectory.'.');
        }
        sort($paths);
        $hashes = [];
        foreach ($paths as $path) {
            $digest = is_file($path) ? @hash_file('sha256', $path) : false;
            if ($digest === false) { throw new InvalidArgumentException('Cannot read XML mapping or validation schema: '.$path); }
            $hashes[basename($path)] = $digest;
        }
        $driverPath = (new ReflectionClass(XmlDriver::class))->getFileName();
        $schema = dirname($driverPath, 4).'/doctrine-mapping.xsd';
        $schemaHash = is_file($schema) ? @hash_file('sha256', $schema) : false;
        if ($schemaHash === false) { throw new InvalidArgumentException('Cannot read XML mapping or validation schema: '.$schema); }
        return hash('sha256', serialize([$this->identity(), $hashes, $schemaHash]));
    }

    /** Render validated models without adding timestamps, local paths, credentials, or runtime state.
     * The generator captures the fingerprint before reading XML. A second check here rejects an
     * in-place edit during generation before any generated file is published.
     * @param array<class-string, Model> $models Complete catalog already validated by MappingReader.
     * @param string $fingerprint Release fingerprint captured before validation.
     * @return string Deterministic UTF-8 JSON with a generated-file ownership marker.
     * @throws InvalidArgumentException If enum labels are invalid or mappings change during generation.
     * @throws LogicException If one enum type has conflicting definitions in this project.
     * @throws JsonException If mapping text cannot be encoded as JSON.
     * @throws \OutOfBoundsException If Composer cannot identify a required package.
     */
    public function render(array $models, string $fingerprint): string
    {
        $tables = [];
        $enums = [];
        foreach ($models as $model) {
            $tables[] = $model->table;
            foreach ($model->fields as $field) {
                $labels = $field->labels();
                if ($labels !== []) {
                    // Validate without registering process-global DBAL types during code generation.
                    new OrdinalEnumType($labels);
                    if (isset($enums[$field->type]) && $enums[$field->type] !== $labels) {
                        throw new LogicException('Conflicting enum registration for '.$field->type.'.');
                    }
                    $enums[$field->type] = $labels;
                }
            }
        }
        if ($fingerprint !== $this->fingerprint()) {
            throw new InvalidArgumentException('Doctrine mappings changed during generation; deploy a complete release and run commonorm build again.');
        }
        $information = new RuntimeMappingInformation($fingerprint, $enums, $tables);
        return json_encode(['_generated' => Files::MARKER, 'identity' => $this->identity(),
            'summary' => $information->toCache()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /** Read the release artifact without discovering mappings or opening XML/XSD files.
     * Missing artifacts retain compatibility with projects built before this feature. Invalid
     * artifacts are logged and let ordinary runtime initialization use full validation instead.
     * @return RuntimeMappingInformation|null Compatible summary, or null for a missing/invalid artifact.
     * @throws \OutOfBoundsException If Composer cannot identify a required package.
     */
    public function load(): ?RuntimeMappingInformation
    {
        $path = $this->path();
        if (!file_exists($path)) { return null; }
        $contents = is_file($path) ? @file_get_contents($path) : false;
        $information = null;
        if ($contents !== false) {
            try {
                $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
                $summary = is_array($payload) ? ($payload['summary'] ?? null) : null;
                $fingerprint = is_array($summary) ? ($summary['fingerprint'] ?? null) : null;
                if (is_string($fingerprint) && preg_match('/^[a-f0-9]{64}$/D', $fingerprint)
                    && ($payload['_generated'] ?? null) === Files::MARKER && ($payload['identity'] ?? null) === $this->identity()) {
                    $information = RuntimeMappingInformation::fromCache($payload['summary'], $fingerprint);
                }
            } catch (JsonException) {
                // JSON is data, never executable PHP. A truncated deployment artifact is a cache miss.
            }
        }
        if ($information === null) {
            $this->log->warning('Discarding an invalid or incompatible commonorm mapping manifest; run commonorm build.', ['path' => $path]);
        }
        return $information;
    }

    /** Refuse stale shipped artifacts before schema or migration work, without changing any file.
     * Legacy projects without an artifact continue through their existing validation boundary.
     * @return void
     * @throws LogicException If a present artifact is invalid, incompatible, or differs from current inputs.
     * @throws InvalidArgumentException If current XML/XSD inputs are missing or unreadable.
     * @throws \OutOfBoundsException If Composer cannot identify a required package.
     */
    public function assertFresh(): void
    {
        if (file_exists($this->path())) {
            $information = $this->load();
            if ($information === null || $information->fingerprint !== $this->fingerprint()) {
                throw new LogicException('The generated commonorm mapping manifest is stale or invalid. Run commonorm build and deploy the matching generated files before running schema or migration commands.');
            }
        }
    }

    /** Describe portable compatibility inputs without reading any mapping, schema, or lock file.
     * Keep absolute roots and temporary paths out of tracked content. Runtime metadata namespaces
     * separately include the actual project root to isolate local caches between deployed projects.
     * @return array{format: string, namespace: string, mappingDirectory: string, sourceDirectory: string, packages: array<string, array{?string, ?string}>} JSON serialization identity.
     * @throws \OutOfBoundsException If Composer cannot identify a required package.
     */
    private function identity(): array
    {
        $packages = [];
        foreach (['rizwanjiwan/commonorm', 'doctrine/orm', 'doctrine/dbal'] as $package) {
            $packages[$package] = [InstalledVersions::getVersion($package), InstalledVersions::getReference($package)];
        }
        return ['format' => self::FORMAT_VERSION, 'namespace' => $this->configuration->namespace,
            'mappingDirectory' => substr($this->configuration->mappingDirectory, strlen($this->configuration->root) + 1),
            'sourceDirectory' => substr($this->configuration->sourceDirectory, strlen($this->configuration->root) + 1), 'packages' => $packages];
    }
}
