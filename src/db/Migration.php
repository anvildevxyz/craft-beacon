<?php

namespace anvildev\beacon\db;

use craft\db\Migration as BaseMigration;

/**
 * Base class for Beacon migrations.
 *
 * On Craft 6, the Yii adapter wraps `safeUp()` and `safeDown()` in a Laravel
 * transaction. MySQL commits implicitly at every schema change, so the
 * adapter's final `commit()` then fails with "There is no active transaction",
 * the migration is not recorded, and the site stays in maintenance mode.
 * Laravel does not wrap migrations in a transaction on MySQL for this reason,
 * and this class does the same. Craft 5 and Postgres keep the transaction.
 *
 * @author Anvil Dev
 * @since 2.0.0
 */
abstract class Migration extends BaseMigration
{
    /**
     * @inheritdoc
     */
    public function up(bool $throwExceptions = false): bool
    {
        if (!self::schemaChangesCommit()) {
            return parent::up($throwExceptions);
        }

        try {
            if ($this->safeUp() === false) {
                return false;
            }
        } catch (\Throwable $e) {
            if ($throwExceptions) {
                throw $e;
            }
            echo 'Exception: ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ")\n";
            return false;
        }

        $this->afterUp();
        return true;
    }

    /**
     * @inheritdoc
     */
    public function down(bool $throwExceptions = false): bool
    {
        if (!self::schemaChangesCommit()) {
            return parent::down($throwExceptions);
        }

        try {
            if ($this->safeDown() === false) {
                return false;
            }
        } catch (\Throwable $e) {
            if ($throwExceptions) {
                throw $e;
            }
            echo 'Exception: ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ")\n";
            return false;
        }

        $this->afterDown();
        return true;
    }

    /**
     * Whether the migration runs on Craft 6 against a database that commits at
     * every schema change (MySQL and MariaDB).
     */
    private static function schemaChangesCommit(): bool
    {
        if (!class_exists(\Illuminate\Support\Facades\DB::class) || !class_exists(\CraftCms\Cms\Database\Migration::class)) {
            return false;
        }

        return in_array(\Illuminate\Support\Facades\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
