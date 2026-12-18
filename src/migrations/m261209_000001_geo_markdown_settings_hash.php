<?php

namespace anvildev\beacon\migrations;

use anvildev\beacon\db\Migration;

/**
 * Adds `settingsHash` to the stored GEO Markdown (issue #90). The column holds
 * the fingerprint of the settings that built the row. Beacon rebuilds a row
 * whose fingerprint does not match the current settings. Existing rows get
 * null, so Beacon rebuilds each of them one time. Idempotent: a fresh
 * {@see Install} already creates the column.
 */
class m261209_000001_geo_markdown_settings_hash extends Migration
{
    private const TABLE = '{{%beacon_geo_markdown}}';
    private const COLUMN = 'settingsHash';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE) || $this->db->columnExists(self::TABLE, self::COLUMN)) {
            return true;
        }

        $this->addColumn(self::TABLE, self::COLUMN, $this->string(64)->after('hash'));

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists(self::TABLE, self::COLUMN)) {
            $this->dropColumn(self::TABLE, self::COLUMN);
        }
        return true;
    }
}
