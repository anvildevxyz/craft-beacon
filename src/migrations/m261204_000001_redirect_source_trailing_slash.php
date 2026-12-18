<?php

namespace anvildev\beacon\migrations;

use anvildev\beacon\db\Migration;
use craft\db\Query;

/**
 * Removes the trailing slash from exact and glob redirect sources (issue #76).
 * Request paths have no trailing slash, so these redirects never matched.
 *
 * If a redirect would then replace one that works, because it comes first in the
 * match order, the migration disables it.
 */
class m261204_000001_redirect_source_trailing_slash extends Migration
{
    private const TABLE = '{{%beacon_redirects}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return true;
        }

        $rows = (new Query())
            ->select(['id', 'sourceUri', 'type', 'propagationMethod', 'sortOrder'])
            ->from(self::TABLE)
            ->where(['type' => ['exact', 'glob']])
            ->andWhere(['like', 'sourceUri', '/%', false])
            ->andWhere(['or', ['like', 'sourceUri', '%/', false], ['like', 'sourceUri', '%/?%', false]])
            ->all($this->db);

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $oldSource = (string) $row['sourceUri'];
            [$path, $query] = array_pad(explode('?', $oldSource, 2), 2, null);
            $path = rtrim($path, '/');
            $newSource = ($path === '' ? '/' : $path) . ($query === null ? '' : '?' . $query);
            if ($newSource === $oldSource) {
                continue;
            }
            if ($this->replacesWorkingRedirect($row, $newSource)) {
                echo "    > disable redirect $id ($oldSource), because another redirect uses $newSource\n";
                $this->update('{{%elements}}', ['enabled' => false], ['id' => $id]);
            }
            $this->update(self::TABLE, ['sourceUri' => $newSource], ['id' => $id]);
            // The source is also the element title.
            $this->update('{{%elements_sites}}', ['title' => $newSource], ['elementId' => $id]);
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function replacesWorkingRedirect(array $row, string $newSource): bool
    {
        $others = (new Query())
            ->select(['r.id', 'r.propagationMethod', 'r.sortOrder'])
            ->from(['r' => self::TABLE])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[r.id]]')
            ->innerJoin(['es' => '{{%elements_sites}}'], '[[es.elementId]] = [[r.id]]')
            ->innerJoin(['own' => '{{%elements_sites}}'], '[[own.siteId]] = [[es.siteId]]')
            ->where([
                'r.sourceUri' => $newSource,
                'r.type' => $row['type'],
                'own.elementId' => $row['id'],
                'e.enabled' => true,
                'es.enabled' => true,
                'e.dateDeleted' => null,
            ])
            ->all($this->db);

        foreach ($others as $other) {
            if (self::matchOrder($row) < self::matchOrder($other)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Redirects for one site come first, then `sortOrder` and `id` decide.
     *
     * @param array<string, mixed> $row
     * @return array{int, int, int}
     */
    private static function matchOrder(array $row): array
    {
        return [$row['propagationMethod'] === 'none' ? 0 : 1, (int) $row['sortOrder'], (int) $row['id']];
    }
}
