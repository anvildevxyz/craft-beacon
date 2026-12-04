<?php

namespace anvildev\beacon\migrations;

use craft\db\Migration;
use craft\db\Query;

/**
 * Removes the trailing slash from exact and glob redirect sources (issue #76).
 * Request paths have no trailing slash, so these redirects never matched.
 *
 * If an enabled redirect already uses the new source on the same site, the
 * redirect keeps its old source. Otherwise it could replace the one that works.
 */
class m261204_000001_redirect_source_trailing_slash extends Migration
{
    private const TABLE = '{{%beacon_redirects}}';

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return true;
        }

        // Match order, so that the first of two equal sources gets the new source.
        $rows = (new Query())
            ->select(['id', 'sourceUri', 'type'])
            ->from(self::TABLE)
            ->where(['type' => ['exact', 'glob']])
            ->andWhere(['like', 'sourceUri', '/%', false])
            ->andWhere(['or', ['like', 'sourceUri', '%/', false], ['like', 'sourceUri', '%/?%', false]])
            ->orderBy([
                new \yii\db\Expression("[[propagationMethod]] = 'none' DESC"),
                'sortOrder' => SORT_ASC,
                'id' => SORT_ASC,
            ])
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
            if ($this->isClaimed($id, $newSource, (string) $row['type'])) {
                echo "    > redirect $id keeps the source $oldSource, because another redirect uses $newSource\n";
                continue;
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

    private function isClaimed(int $id, string $source, string $type): bool
    {
        return (new Query())
            ->from(['r' => self::TABLE])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[r.id]]')
            ->innerJoin(['es' => '{{%elements_sites}}'], '[[es.elementId]] = [[r.id]]')
            ->innerJoin(['own' => '{{%elements_sites}}'], '[[own.siteId]] = [[es.siteId]]')
            ->where([
                'r.sourceUri' => $source,
                'r.type' => $type,
                'own.elementId' => $id,
                'e.enabled' => true,
                'es.enabled' => true,
                'e.dateDeleted' => null,
            ])
            ->andWhere(['not', ['r.id' => $id]])
            ->exists($this->db);
    }
}
