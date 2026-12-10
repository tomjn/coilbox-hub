<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

/**
 * For tests that search with MariaDB's full text index (#989). InnoDB adds a
 * row to the index only when its transaction commits, so a test inside
 * `RefreshDatabase`'s transaction would find nothing. On MariaDB this commits
 * that transaction before the test and puts every table back as it was after
 * it. SQLite searches with `like`, so its tests keep the transaction. Use it
 * beside `RefreshDatabase`.
 *
 * It reads and writes through PDO, so a test's `DB::beforeExecuting` failure
 * (see `SeedsMapRows::failQueriesOn`) cannot stop the clean up.
 */
trait SearchesCommittedRows
{
    /** @var array<string, list<array<string, mixed>>>|null null when the test kept its transaction */
    private ?array $rowsBeforeTest = null;

    protected function setUpSearchesCommittedRows(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }
        DB::commit();
        $pdo = DB::connection()->getPdo();
        $this->rowsBeforeTest = [];
        foreach ($this->tablesWithRows() as $table) {
            $this->rowsBeforeTest[$table] = $pdo->query('select * from '.$this->quoted($table))->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    protected function tearDownSearchesCommittedRows(): void
    {
        if ($this->rowsBeforeTest === null) {
            return;
        }
        // `RefreshDatabase` disconnected just before.
        $pdo = DB::reconnect()->getPdo();
        $pdo->exec('set foreign_key_checks = 0');
        foreach ($this->tablesWithRows() as $table) {
            $pdo->exec('delete from '.$this->quoted($table));
        }
        foreach ($this->rowsBeforeTest as $table => $rows) {
            $generated = array_column(array_filter(Schema::getColumns($table), fn (array $column) => ($column['generation'] ?? null) !== null), 'name');
            foreach ($rows as $row) {
                $row = array_diff_key($row, array_flip($generated));
                $pdo->prepare('insert into '.$this->quoted($table).' ('.implode(', ', array_map($this->quoted(...), array_keys($row))).')'
                    .' values ('.implode(', ', array_fill(0, count($row), '?')).')')->execute(array_values($row));
            }
        }
        $pdo->exec('set foreign_key_checks = 1');
        // `RefreshDatabase` found no transaction to roll back, so it would migrate afresh for the next test.
        RefreshDatabaseState::$migrated = true;
    }

    /**
     * The tables holding a row, other than `migrations`, found in one query.
     *
     * @return list<string>
     */
    private function tablesWithRows(): array
    {
        $tables = array_values(array_diff(Schema::getTableListing(DB::connection()->getDatabaseName(), false), ['migrations']));
        $checks = array_map(fn (string $table) => 'select '.DB::connection()->getPdo()->quote($table).' as name from (select 1 from '
            .$this->quoted($table).' limit 1) as held', $tables);

        return array_column(DB::connection()->getPdo()->query(implode(' union all ', $checks))->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    private function quoted(string $name): string
    {
        return DB::connection()->getQueryGrammar()->wrap($name);
    }
}
