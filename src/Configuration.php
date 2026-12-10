<?php

declare(strict_types=1);

namespace rizwanjiwan\commonorm;

use InvalidArgumentException;
use Pdo\Mysql;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\common\classes\LogManager;

/** Typed, validated settings read from commonpub or supplied explicitly by an embedding application. */
class Configuration
{
    /** Shared application configuration file understood by commonpub. */
    public const string FILE_NAME = 'config';
    /** Tracked example containing safe defaults rather than local credentials. */
    public const string EXAMPLE_FILE_NAME = 'config.example';
    /** Default namespace for generated model APIs. */
    public const string DEFAULT_NAMESPACE = 'App\\Database';
    /** Default generated PHP directory, relative to the consuming project. */
    public const string DEFAULT_SOURCE_DIRECTORY = 'src/Database';
    /** Mapping files cannot live under config/, because config is the shared application file. */
    public const string DEFAULT_MAPPING_DIRECTORY = 'schema';
    /** Default native migration directory. */
    public const string DEFAULT_MIGRATION_DIRECTORY = 'migrations';
    /** Default standard Doctrine fixture directory. */
    public const string DEFAULT_FIXTURE_DIRECTORY = 'fixtures';

    public readonly string $root;
    public readonly string $namespace;
    public readonly string $sourceDirectory;
    public readonly string $mappingDirectory;
    public readonly string $migrationDirectory;
    public readonly string $fixtureDirectory;
    /** @var array<string, mixed> DBAL's public connection configuration boundary. */
    public readonly array $connection;
    /** Application PSR logger; normal shared loading supplies commonpub's named logger. */
    public readonly LoggerInterface $logger;
    /** Absolute shared temporary root containing production runtime summaries and metadata cache files. */
    public readonly string $temporaryDirectory;
    /** Whether mappings are validated directly and metadata remains process-local for development/test. */
    public readonly bool $developmentMode;

    /** Capture explicit settings without initializing commonpub's process-wide application state.
     * @param string $root Absolute application root.
     * @param string $namespace Namespace owning generated entities, queries, and repositories.
     * @param array<string, mixed> $connection DBAL connection parameters; load secrets in application configuration.
     * @param string $sourceDirectory Relative source path beneath root.
     * @param string $mappingDirectory Relative Doctrine XML mapping path.
     * @param string $migrationDirectory Relative migration path.
     * @param string $fixtureDirectory Relative fixture path.
     * @param LoggerInterface|null $logger Application logger, or a silent PSR logger.
     * @param string|null $temporaryDirectory Absolute temporary/cache root; defaults beneath this project.
     * @param string $environment Application environment; dev/test validate mappings directly and keep metadata in memory.
     * @return void
     * @throws InvalidArgumentException If paths escape the project or the namespace is invalid.
     */
    public function __construct(
        string $root,
        string $namespace = self::DEFAULT_NAMESPACE,
        array $connection = ['driver' => 'pdo_sqlite', 'path' => ':memory:'],
        string $sourceDirectory = self::DEFAULT_SOURCE_DIRECTORY,
        string $mappingDirectory = self::DEFAULT_MAPPING_DIRECTORY,
        string $migrationDirectory = self::DEFAULT_MIGRATION_DIRECTORY,
        string $fixtureDirectory = self::DEFAULT_FIXTURE_DIRECTORY,
        ?LoggerInterface $logger = null,
        ?string $temporaryDirectory = null,
        string $environment = 'prod'
    ) {
        if (!str_starts_with($root, '/') || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $namespace)) {
            throw new InvalidArgumentException('Use an absolute project root and a valid PHP namespace.');
        }
        foreach ([$sourceDirectory, $mappingDirectory, $migrationDirectory, $fixtureDirectory] as $path) {
            if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\')) {
                throw new InvalidArgumentException('Project directories must be relative paths without traversal.');
            }
        }
        $this->root = rtrim(realpath($root) ?: $root, '/');
        $temporaryDirectory ??= $this->root.'/tmp';
        if (!str_starts_with($temporaryDirectory, '/')) {
            throw new InvalidArgumentException('The temporary directory must be an absolute path.');
        }
        $this->namespace = $namespace;
        $this->sourceDirectory = $this->root.'/'.$sourceDirectory;
        $this->mappingDirectory = $this->root.'/'.$mappingDirectory;
        $this->migrationDirectory = $this->root.'/'.$migrationDirectory;
        $this->fixtureDirectory = $this->root.'/'.$fixtureDirectory;
        $this->connection = $connection;
        $this->logger = $logger ?? new NullLogger();
        $this->temporaryDirectory = rtrim($temporaryDirectory, '/');
        $this->developmentMode = in_array($environment, ['dev', 'test'], true);
    }

    /** Read the application's shared commonpub configuration once without opening its ORM connection.
     * Already initialized commonpub settings remain authoritative. CONFIG_ENV=true enables commonpub's
     * environment-only mode when the project config file is absent. Explicit constructor injection
     * remains available for tests and applications that already own their settings and logger.
     * MySQL SSL paths are passed to PDO when connecting, so deployment-only certificate files
     * are not opened during configuration loading, initialization, or generation.
     * @param string $root Absolute consuming-project root.
     * @param LoggerInterface|null $logger Explicit logger for bootstrap/testing, or commonpub's application logger.
     * @return self Validated paths, native DBAL settings, and the application's commonpub logger.
     * @throws \rizwanjiwan\common\classes\exceptions\FileNotExistException If neither config nor environment mode is available.
     * @throws InvalidArgumentException If settings are invalid or MySQL SSL requires an unavailable PDO driver.
     * @throws \Exception If commonpub cannot configure the application's logger.
     */
    public static function fromCommonConfig(string $root, ?LoggerInterface $logger = null): self
    {
        $root = rtrim(realpath($root) ?: $root, '/');
        Config::init(self::commonPath($root.'/'.self::FILE_NAME));
        // Only fill absent logging/path settings. Existing application choices, including empty
        // passwords and a configured database logger, are preserved by the shared Config service.
        foreach (['TMP_DIR' => self::commonPath($root.'/tmp'), 'LOG_FILE' => self::commonPath($root.'/logs/commonorm.log'), 'LOG_LEV' => 'INFO'] as $key => $default) {
            if (Config::get($key) === false) { Config::set($key, $default); }
        }
        $driver = self::value('DB_DRIVER', Config::get('DB_DATABASE') === false ? 'pdo_sqlite' : 'pdo_mysql');
        if ($driver === 'pdo_sqlite') {
            $path = self::value('DB_PATH', 'var/database.sqlite');
            if ($path !== ':memory:' && !str_starts_with($path, '/')) { $path = $root.'/'.$path; }
            $connection = ['driver' => $driver, 'path' => $path];
        } elseif ($driver === 'pdo_mysql') {
            $port = self::value('DB_PORT', '3306');
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) { throw new InvalidArgumentException('DB_PORT must be between 1 and 65535.'); }
            // Arrays are confined to DBAL's connection configuration boundary.
            $connection = ['driver' => $driver, 'host' => self::value('DB_HOST', '127.0.0.1'), 'port' => (int) $port,
                'dbname' => self::value('DB_DATABASE', 'app'), 'user' => self::value('DB_LOGIN', 'app'),
                'password' => self::value('DB_PASSWORD', ''), 'charset' => self::value('DB_CHARSET', 'utf8mb4')];
            $sslCa = self::value('DB_SSL_CA', '');
            $sslCert = self::value('DB_SSL_CERT', '');
            $sslKey = self::value('DB_SSL_KEY', '');
            $verifyServer = strtolower(self::value('DB_SSL_VERIFY_SERVER_CERT', 'true'));
            if (!in_array($verifyServer, ['true', 'false'], true)) {
                throw new InvalidArgumentException('DB_SSL_VERIFY_SERVER_CERT must be true or false.');
            }
            if ($sslCa !== '' || $sslCert !== '' || $sslKey !== '') {
                if (!extension_loaded('pdo_mysql')) {
                    throw new InvalidArgumentException('MySQL SSL settings require the pdo_mysql extension.');
                }
                $connection['driverOptions'] = [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => $verifyServer === 'true'];
                // Certificate locations belong to the machine opening the connection. Resolve
                // relative paths without requiring those files on the machine generating models.
                foreach ([Mysql::ATTR_SSL_CA => $sslCa, Mysql::ATTR_SSL_CERT => $sslCert, Mysql::ATTR_SSL_KEY => $sslKey] as $option => $path) {
                    if ($path !== '') {
                        $connection['driverOptions'][$option] = str_starts_with($path, '/') ? $path : $root.'/'.$path;
                    }
                }
            }
        } else {
            throw new InvalidArgumentException('DB_DRIVER must be pdo_mysql or pdo_sqlite.');
        }
        return new self($root, self::value('COMMONORM_NAMESPACE', self::DEFAULT_NAMESPACE), $connection,
            self::value('COMMONORM_SOURCE_DIR', self::DEFAULT_SOURCE_DIRECTORY), self::value('COMMONORM_MAPPING_DIR', self::DEFAULT_MAPPING_DIRECTORY),
            self::value('COMMONORM_MIGRATION_DIR', self::DEFAULT_MIGRATION_DIRECTORY), self::value('COMMONORM_FIXTURE_DIR', self::DEFAULT_FIXTURE_DIRECTORY),
            $logger ?? LogManager::createLogger('Commonorm'), Config::getTmpDir(), self::value('ENV', 'prod'));
    }

    /** Convert an absolute project path into the suffix expected by commonpub's path APIs.
     * Commonpub resolves config, LOG_FILE, and TMP_DIR from its own installed classes directory.
     * Deriving the relative suffix from that real location also supports Composer symlink installs.
     * @param string $absolutePath Absolute destination; it need not exist yet.
     * @return string Slash-prefixed relative suffix accepted by commonpub.
     * @throws InvalidArgumentException If the destination is not absolute.
     */
    public static function commonPath(string $absolutePath): string
    {
        if (!str_starts_with($absolutePath, '/')) { throw new InvalidArgumentException('Commonpub paths require an absolute destination.'); }
        $base = explode('/', trim(dirname((new ReflectionClass(Config::class))->getFileName()), '/'));
        $destination = explode('/', trim($absolutePath, '/'));
        $shared = 0;
        while ($shared < count($base) && $shared < count($destination) && $base[$shared] === $destination[$shared]) { $shared++; }
        $suffix = str_repeat('/..', count($base) - $shared);
        $remaining = array_slice($destination, $shared);
        if ($remaining !== []) { $suffix .= '/'.implode('/', $remaining); }
        return $suffix === '' ? '/.' : $suffix;
    }

    /** Apply a default only when commonpub reports a missing key, preserving empty and zero values.
     * @param string $key Shared configuration key.
     * @param string $default Value used only for an absent key.
     * @return string Configured string or the explicit default.
     * @throws InvalidArgumentException If shared state contains an unexpected non-string value.
     */
    private static function value(string $key, string $default): string
    {
        $value = Config::get($key);
        if ($value === false) { return $default; }
        if (!is_string($value)) { throw new InvalidArgumentException('Invalid configuration value for '.$key.'.'); }
        return $value;
    }
}
