<?php

declare(strict_types=1);

namespace Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use rizwanjiwan\common\classes\Config;
use rizwanjiwan\commonorm\Configuration;
use rizwanjiwan\commonorm\Console\Application;
use rizwanjiwan\commonorm\Generation\Generator;
use rizwanjiwan\commonorm\Runtime\Project;
use Symfony\Component\Console\Tester\CommandTester;

/** Prove shared settings establish TLS for runtime and CLI connections requiring a client certificate. */
#[Group('mysql')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class MySqlSslTest extends PackageTestCase
{
    private ?Connection $admin = null;
    private ?string $databaseName = null;
    private ?string $userName = null;
    private bool $ownsDatabase = false;
    private bool $ownsUser = false;

    /** Create a disposable database and REQUIRE X509 account; use only generated test certificates.
     * @return void
     * @throws \Exception If isolated resources, shared settings, or generated models cannot be prepared.
     */
    protected function setUp(): void
    {
        if (getenv('COMMONORM_MYSQL_TESTS') !== '1' || getenv('COMMONORM_MYSQL_SSL_CA') === false) {
            self::markTestSkipped('Use the package compose environment to run isolated MySQL client-certificate tests.');
        }
        parent::setUp();
        putenv('CONFIG_ENV');
        putenv('DB_LOG_TABLE=');
        $parameters = ['driver' => 'pdo_mysql', 'host' => getenv('COMMONORM_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('COMMONORM_MYSQL_PORT') ?: 3306), 'user' => getenv('COMMONORM_MYSQL_USER') ?: 'commonorm',
            'password' => getenv('COMMONORM_MYSQL_PASSWORD') ?: '', 'charset' => 'utf8mb4'];
        $this->admin = DriverManager::getConnection($parameters);
        $suffix = bin2hex(random_bytes(6));
        $this->databaseName = 'commonorm_test_ssl_'.$suffix;
        $this->userName = 'commonorm_tls_'.$suffix;
        $password = bin2hex(random_bytes(16));
        try {
            $this->admin->executeStatement('CREATE DATABASE '.$this->admin->quoteIdentifier($this->databaseName).' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $this->ownsDatabase = true;
            $account = $this->admin->quote($this->userName)."@'%'";
            $this->admin->executeStatement('CREATE USER '.$account.' IDENTIFIED BY '.$this->admin->quote($password).' REQUIRE X509');
            $this->ownsUser = true;
            $this->admin->executeStatement('GRANT ALL ON '.$this->admin->quoteIdentifier($this->databaseName).'.* TO '.$account);
            $values = ['COMMONORM_NAMESPACE' => $this->configuration->namespace, 'DB_DRIVER' => 'pdo_mysql',
                'DB_HOST' => $parameters['host'], 'DB_PORT' => (string) $parameters['port'], 'DB_DATABASE' => $this->databaseName,
                'DB_LOGIN' => $this->userName, 'DB_PASSWORD' => $password, 'DB_SSL_CA' => getenv('COMMONORM_MYSQL_SSL_CA'),
                'DB_SSL_CERT' => getenv('COMMONORM_MYSQL_SSL_CERT'), 'DB_SSL_KEY' => getenv('COMMONORM_MYSQL_SSL_KEY'),
                'ENV' => 'prod', 'LOG_LEV' => 'ERROR', 'LOG_FILE' => Configuration::commonPath($this->configuration->root.'/logs/test.log'),
                'TMP_DIR' => Configuration::commonPath($this->configuration->root.'/tmp')];
            $contents = "# Isolated TLS test settings.\n";
            foreach ($values as $key => $value) { $contents .= $key.'='.$value."\n"; }
            file_put_contents($this->configuration->root.'/config', $contents);
            $this->project = new Project($this->configuration->root);
            $this->configuration = $this->project->configuration();
            mkdir($this->configuration->mappingDirectory, 0775, true);
            mkdir($this->configuration->migrationDirectory, 0775, true);
            $xml = <<<'XML'
<doctrine-mapping xmlns="http://doctrine-project.org/schemas/orm/doctrine-mapping">
  <entity name="NAMESPACE\entities\Widget" table="widgets" repository-class="NAMESPACE\repositories\WidgetRepository">
    <id name="id" type="integer"><generator strategy="IDENTITY"/></id>
    <field name="name" type="string" length="80"/>
  </entity>
</doctrine-mapping>
XML;
            $mapping = $this->configuration->mappingDirectory.'/'.str_replace('\\', '.', $this->configuration->namespace).'.entities.Widget.dcm.xml';
            file_put_contents($mapping, str_replace('NAMESPACE', $this->configuration->namespace, $xml));
            (new Generator($this->configuration))->build();
        } catch (\Throwable $exception) {
            $this->dropOwnedResources();
            throw $exception;
        }
    }

    /** Remove only the test database and account successfully created by this fixture.
     * @return void
     * @throws \Exception If owned-resource cleanup fails.
     */
    protected function tearDown(): void
    {
        try { $this->dropOwnedResources(); }
        finally { parent::tearDown(); }
    }

    /** ORM writes, schema validation, and baselining use the same verified TLS connection settings.
     * @return void
     * @throws \Exception If TLS authentication, persistence, or CLI execution fails.
     */
    public function testOrmAndCliUseClientCertificateTls(): void
    {
        $application = Application::create($this->configuration->root, $this->project);
        $create = new CommandTester($application->find('orm:schema-tool:create'));
        self::assertSame(0, $create->execute([], ['interactive' => false]), $create->getDisplay());
        $class = $this->generated('entities\\Widget');
        $widget = (new $class())->setName('TLS fixture');
        $class::getRepository()->save($widget);
        self::assertSame($widget->getId(), $class::getRepository()->query()->filterByName('TLS fixture')->requireOne()->getId());
        $connection = $this->project->getDefaultManager()->getConnection();
        self::assertNotEmpty($connection->fetchAssociative("SHOW SESSION STATUS LIKE 'Ssl_cipher'")['Value']);
        self::assertStringStartsWith('TLS', $connection->fetchAssociative("SHOW SESSION STATUS LIKE 'Ssl_version'")['Value']);
        $validate = new CommandTester($application->find('orm:validate-schema'));
        self::assertSame(0, $validate->execute([], ['interactive' => false]), $validate->getDisplay());
        $diff = new CommandTester($application->find('migrations:diff'));
        self::assertSame(0, $diff->execute(['--from-empty-schema' => true], ['interactive' => false]), $diff->getDisplay());
        $versions = glob($this->configuration->migrationDirectory.'/Version*.php');
        self::assertCount(1, $versions);
        $version = $this->configuration->namespace.'\\migrations\\'.basename($versions[0], '.php');
        $application = Application::create($this->configuration->root, $this->project);
        $baseline = new CommandTester($application->find('propel:baseline'));
        self::assertSame(0, $baseline->execute(['version' => $version], ['interactive' => false]), $baseline->getDisplay());
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));

        // Existing consumers may explicitly retain their previous verification setting.
        Config::set('DB_SSL_VERIFY_SERVER_CERT', 'false');
        $legacy = (new Project($this->configuration->root))->getDefaultManager()->getConnection();
        self::assertNotEmpty($legacy->fetchAssociative("SHOW SESSION STATUS LIKE 'Ssl_cipher'")['Value']);
    }

    /** A TLS account requiring X509 refuses a connection with only a CA and no client certificate.
     * @return void
     * @throws Exception Expected rejection of the unauthenticated client connection.
     */
    public function testMissingClientCertificateIsRejected(): void
    {
        Config::set('DB_SSL_CERT', '');
        Config::set('DB_SSL_KEY', '');
        $this->expectException(Exception::class);
        (new Project($this->configuration->root))->getDefaultManager()->getConnection()->fetchOne('SELECT 1');
    }

    /** A deployment-only path is accepted by configuration but an absent file fails when PDO connects.
     * @return void
     * @throws Exception Expected rejection of a missing client certificate file.
     */
    public function testMissingCertificateFileFailsAtConnectionTime(): void
    {
        Config::set('DB_SSL_CERT', $this->configuration->root.'/missing-client-cert.pem');
        $project = new Project($this->configuration->root);
        self::assertSame($this->configuration->root.'/missing-client-cert.pem', $project->configuration()->connection['driverOptions'][\Pdo\Mysql::ATTR_SSL_CERT]);
        $this->expectException(Exception::class);
        // PDO may also emit an expected OpenSSL warning before throwing the DBAL connection exception.
        @$project->getDefaultManager()->getConnection()->fetchOne('SELECT 1');
    }

    /** Default server verification refuses a certificate chain outside the configured trusted CA.
     * @return void
     * @throws Exception Expected rejection of an untrusted server certificate.
     */
    public function testUntrustedServerCertificateIsRejected(): void
    {
        Config::set('DB_SSL_CA', (string) getenv('COMMONORM_MYSQL_SSL_CERT'));
        $this->expectException(Exception::class);
        // OpenSSL's accompanying warning is expected; a working plaintext fallback must never pass.
        @(new Project($this->configuration->root))->getDefaultManager()->getConnection()->fetchOne('SELECT 1');
    }

    /** Drop resources only after this test recorded successful creation, even if setup failed midway.
     * @return void
     * @throws \Exception If MySQL cannot remove an owned test resource.
     */
    private function dropOwnedResources(): void
    {
        if ($this->admin !== null) {
            if ($this->ownsDatabase && $this->databaseName !== null) {
                $this->admin->executeStatement('DROP DATABASE '.$this->admin->quoteIdentifier($this->databaseName));
                $this->ownsDatabase = false;
            }
            if ($this->ownsUser && $this->userName !== null) {
                $this->admin->executeStatement('DROP USER '.$this->admin->quote($this->userName)."@'%'");
                $this->ownsUser = false;
            }
            $this->admin->close();
        }
    }
}
