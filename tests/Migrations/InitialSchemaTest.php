<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261220000000;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 2).'/migrations/Version20261220000000.php';

final class InitialSchemaTest extends TestCase
{
    private const TABLES = [
        'account_passkey', 'account_token', 'admin_audit_entry', 'app_user',
        'profile', 'profile_affiliation', 'profile_handle', 'profile_membership',
        'profile_verification', 'site_settings', 'work_email_challenge', 'world_id_verification',
    ];

    private function migration(): Version20261220000000
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0']);

        return new Version20261220000000($connection, new NullLogger());
    }

    public function testFreshInstallationCreatesTablesInDependencyOrderAndOnlySeedsSiteSettings(): void
    {
        $migration = $this->migration();
        self::assertFalse($migration->isTransactional());
        $migration->up(new Schema());
        $queries = $migration->getSql();
        $seed = array_pop($queries);
        $tables = [];
        foreach ($queries as $query) {
            $sql = $query->getStatement();
            self::assertSame(1, preg_match('/^CREATE TABLE (\w+) /', $sql, $match));
            preg_match_all('/REFERENCES (\w+) /', $sql, $references);
            foreach ($references[1] as $target) {
                self::assertContains($target, $tables, $match[1].' references a missing table.');
            }
            $tables[] = $match[1];
        }
        sort($tables);
        self::assertSame(self::TABLES, $tables);
        self::assertSame('INSERT INTO site_settings (id, sitemap_revision) VALUES (?, ?)', $seed->getStatement());
        [$id, $revision] = $seed->getParameters();
        self::assertSame('site', $id);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $revision);

        $second = $this->migration();
        $second->up(new Schema());
        $queries = $second->getSql();
        self::assertNotSame($revision, array_pop($queries)->getParameters()[1]);
    }

    public static function existingTables(): iterable
    {
        foreach (self::TABLES as $table) {
            yield $table => [$table];
        }
    }

    #[DataProvider('existingTables')]
    public function testExistingTableAbortsBeforeAnyDdlIsQueued(string $table): void
    {
        $migration = $this->migration();
        $schema = new Schema();
        $schema->createTable($table);
        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage($table);
        try {
            $migration->up($schema);
        } finally {
            self::assertSame([], $migration->getSql());
        }
    }

    public function testUnsupportedDatabaseIsRejected(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migration = new Version20261220000000($connection, new NullLogger());
        $this->expectException(AbortMigration::class);
        $migration->up(new Schema());
    }

    public function testRollbackCannotDropUserData(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $this->migration()->down(new Schema());
    }
}
