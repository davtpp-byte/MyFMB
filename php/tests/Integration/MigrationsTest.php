<?php
declare(strict_types=1);

namespace FmbTest;

require_once __DIR__ . '/Support.php';

use Fmb\Migrator;

final class MigrationsTest
{
    public function testFreshInstallAppliesSchemaOnceAndIsRepeatable(): void
    {
        $pdo = Support::pdo();
        $migrator = new Migrator($pdo, dirname(__DIR__, 2) . '/app/migrations');
        Assert::same([], $migrator->pending(), 'fresh install already applied by Support');
        Assert::same([], $migrator->migrate(), 'second run is a no-op');
        $tables = array_column($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM), 0);
        foreach (['users', 'accounts', 'transactions', 'user_sessions', 'auth_challenges', 'rate_limits', 'admin_audit_events', 'schema_migrations'] as $t) {
            Assert::true(in_array($t, $tables, true), "table {$t} exists");
        }
    }

    public function testMoneyColumnsAreIntegerAndCheckConstraintsHold(): void
    {
        Support::reset();
        $pdo = Support::pdo();
        $type = $pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'accounts' AND COLUMN_NAME = 'balance'")->fetchColumn();
        Assert::same('bigint', $type, 'balance is an integer column');
        $user = Support::user();
        $this->expectRejected(fn () => Support::account($user, 3_000_000_000), 'balance outside the signed 32-bit bound');
    }

    public function testRejectsInvalidEnumerationValues(): void
    {
        Support::reset();
        $user = Support::user();
        $this->expectRejected(fn () => \Fmb\Db::run("UPDATE users SET role = 'SUPERUSER' WHERE id = ?", [$user]), 'unknown role');
    }

    private function expectRejected(callable $fn, string $why): void
    {
        try {
            $fn();
        } catch (\PDOException) {
            return;
        }
        throw new \RuntimeException("expected database to reject: {$why}");
    }
}
