<?php

namespace anvildev\beacon\migrations;

use anvildev\beacon\db\Migration;

/**
 * Adds the entry-type meta mapping tier (issue #61): an
 * `entryTypeMetaDefaults` JSON column on the settings row, which maps
 * `sectionHandle => entryTypeHandle => {titleField, descriptionField,
 * imageField, ogType, twitterCard}`. Idempotent — safe on re-run and
 * alongside a fresh {@see Install}, which already creates the column.
 */
class m261202_000001_entry_type_meta_defaults extends Migration
{
    private const TABLE = '{{%beacon_settings}}';
    private const COLUMN = 'entryTypeMetaDefaults';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE) || $this->db->columnExists(self::TABLE, self::COLUMN)) {
            return true;
        }

        $this->addColumn(self::TABLE, self::COLUMN, $this->longText());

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
