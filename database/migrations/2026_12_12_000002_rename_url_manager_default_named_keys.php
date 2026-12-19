<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The create migrations name these keys explicitly, but an install created before they did holds the name Laravel
 * derives from the columns. This gives such an install the name a fresh install gets, and changes nothing when the
 * old name is absent or the new one is already there.
 */
return new class extends Migration
{
    /** @var list<array{string, list<string>, string, string}> base table, columns, key type, the name a fresh install gets */
    private const array KEYS = [
        ['url_manager_not_found_opportunities', ['redirect_rule_id'], 'foreign', 'url_manager_not_found_opportunities_redirect_rule_fk'],
        ['url_manager_redirect_rules', ['site_id', 'language_id', 'status'], 'index', 'url_manager_redirect_rules_site_language_status_index'],
    ];

    public function up(): void
    {
        foreach (self::KEYS as [$base, $columns, $type, $legacyShort]) {
            $this->rename($base, $columns, $type, TableName::namedIndex($base, $legacyShort));
        }
    }

    /**
     * @migration-forward-only The explicit names are the ones a fresh install gets, so a rollback keeps them.
     */
    public function down(): void {}

    /** @param list<string> $columns */
    private function rename(string $base, array $columns, string $type, string $short): void
    {
        $table = TableName::resolve($base);
        if (! Schema::hasTable($table)) {
            return;
        }

        $connection = Schema::getConnection();
        $prefix = $connection->getConfig('prefix_indexes') === true ? $connection->getTablePrefix() : '';
        $legacy = str_replace(['-', '.'], '_', strtolower($prefix . $table . '_' . implode('_', $columns) . '_' . $type));
        if ($legacy === $short) {
            return;
        }

        if ($type === 'foreign') {
            $this->renameForeignKey($table, $legacy, $short);

            return;
        }

        $names = array_column(Schema::getIndexes($table), 'name');
        if (! in_array($legacy, $names, true) || in_array($short, $names, true)) {
            return;
        }

        // capell-security-scan: dynamic-table renames indexes on the tables listed in KEYS
        Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->renameIndex($legacy, $short));
    }

    /**
     * The schema builder cannot rename a foreign key, so the new key is added before the old one is dropped: a
     * failure leaves the old key in place. MySQL and MariaDB keep an index under the old key's name, which is renamed
     * last. SQLite reports no foreign-key names, so it has nothing to rename.
     */
    private function renameForeignKey(string $table, string $legacy, string $short): void
    {
        $keys = Schema::getForeignKeys($table);
        $names = array_column($keys, 'name');
        if (in_array($legacy, $names, true)) {
            if (! in_array($short, $names, true)) {
                $foreignKey = array_values(array_filter($keys, static fn (array $key): bool => $key['name'] === $legacy))[0];
                // The schema builder reports the referenced table with the connection's prefix, which on() adds again.
                $tablePrefix = Schema::getConnection()->getTablePrefix();
                $foreignTable = $tablePrefix !== '' && str_starts_with($foreignKey['foreign_table'], $tablePrefix)
                    ? substr($foreignKey['foreign_table'], strlen($tablePrefix))
                    : $foreignKey['foreign_table'];
                // capell-security-scan: dynamic-table renames indexes on the tables listed in KEYS
                Schema::table($table, static function (Blueprint $blueprint) use ($foreignKey, $foreignTable, $short): void {
                    $definition = $blueprint->foreign($foreignKey['columns'], $short)
                        ->references($foreignKey['foreign_columns'])
                        ->on($foreignTable);
                    // A server that reports no rule for a key gets none here, so it keeps its own default.
                    if (is_string($foreignKey['on_update'])) {
                        $definition->onUpdate($foreignKey['on_update']);
                    }

                    if (is_string($foreignKey['on_delete'])) {
                        $definition->onDelete($foreignKey['on_delete']);
                    }
                });
            }

            // capell-security-scan: dynamic-table renames indexes on the tables listed in KEYS
            Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dropForeign($legacy));
        }

        $indexes = array_column(Schema::getIndexes($table), 'name');
        if (! in_array($legacy, $indexes, true)) {
            return;
        }

        // capell-security-scan: dynamic-table renames indexes on the tables listed in KEYS
        Schema::table($table, static fn (Blueprint $blueprint) => in_array($short, $indexes, true)
            ? $blueprint->dropIndex($legacy)
            : $blueprint->renameIndex($legacy, $short));
    }
};
