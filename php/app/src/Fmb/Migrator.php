<?php
declare(strict_types=1);

namespace Fmb;

use PDO;
use RuntimeException;

/**
 * Applies app/migrations/*.sql in filename order, once each, recorded in schema_migrations.
 * Serialized with a MySQL advisory lock. Never seeds data and never drops anything.
 */
final class Migrator
{
    public function __construct(private readonly PDO $pdo, private readonly string $dir)
    {
    }

    /** @return list<string> filenames applied during this run */
    public function migrate(): array
    {
        $lock = $this->pdo->query("SELECT GET_LOCK('fmb_migrations', 30)")->fetchColumn();
        if ((string) $lock !== '1') {
            throw new RuntimeException('Another migration is running.');
        }
        try {
            $this->ensureTable();
            $applied = $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
            $ran = [];
            foreach ($this->files() as $file) {
                $version = basename($file);
                if (in_array($version, $applied, true)) {
                    continue;
                }
                $sql = file_get_contents($file);
                if ($sql === false) {
                    throw new RuntimeException("Cannot read migration {$version}.");
                }
                // DDL commits implicitly on MySQL, so each file is recorded immediately after it runs.
                $this->pdo->exec($sql);
                $stmt = $this->pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
                $stmt->execute([$version]);
                $ran[] = $version;
            }
            return $ran;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('fmb_migrations')");
        }
    }

    /** @return list<string> */
    public function pending(): array
    {
        $this->ensureTable();
        $applied = $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter(array_map('basename', $this->files()), static fn (string $v) => !in_array($v, $applied, true)));
    }

    private function ensureTable(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = glob(rtrim($this->dir, '/') . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        return $files;
    }
}
