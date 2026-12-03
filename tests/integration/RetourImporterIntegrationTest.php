<?php

namespace anvildev\beacon\tests\integration;

use anvildev\beacon\elements\RedirectElement;
use anvildev\beacon\enums\RedirectSource;
use anvildev\beacon\Plugin;
use anvildev\beacon\services\RetourImporter;
use Craft;
use craft\test\TestCase;

/** @group requires-craft */
class RetourImporterIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A temporary table does not commit the transaction of the test on MySQL.
        Craft::$app->getDb()->createCommand('CREATE TEMPORARY TABLE ' . RetourImporter::TABLE . ' (
            [[id]] INTEGER, [[siteId]] INTEGER NULL, [[enabled]] BOOLEAN, [[priority]] INTEGER,
            [[redirectSrcUrlParsed]] VARCHAR(255), [[redirectSrcMatch]] VARCHAR(32),
            [[redirectMatchType]] VARCHAR(32), [[redirectDestUrl]] VARCHAR(255), [[redirectHttpCode]] INTEGER
        )')->execute();
    }

    protected function tearDown(): void
    {
        $temporary = Craft::$app->getDb()->getIsMysql() ? 'TEMPORARY ' : '';
        Craft::$app->getDb()->createCommand("DROP {$temporary}TABLE " . RetourImporter::TABLE)->execute();
        parent::tearDown();
    }

    public function testImportedRedirectsMatchRequests(): void
    {
        $this->addRow(1, '/retour-exact/', '/dest', null);
        $this->addRow(2, '^/retour-regex/(.*)$', '/dest/$1', $this->siteId(), ['redirectMatchType' => 'regexmatch']);
        $this->addRow(3, '/retour-gone', '/dest', null, ['redirectHttpCode' => 410]);

        $result = Plugin::$plugin->retourImporter->import();

        $this->assertSame(2, $result->insertedCount);
        $this->assertSame([3], array_column($result->skipped, 'redirectId'));
        $this->assertSame('/dest', $this->resolve('/retour-exact'));
        $this->assertSame('/dest/a/b', $this->resolve('/Retour-Regex/a/b'));
        $this->assertSame(2, $this->importedCount());
    }

    public function testRegexRulesKeepPriorityAndLetterCase(): void
    {
        $regex = ['redirectMatchType' => 'regexmatch'];
        $this->addRow(1, '^/retour-p/(.*)$', '/general/$1', $this->siteId(), $regex + ['priority' => 9]);
        $this->addRow(2, '^/retour-p/special$', '/special', null, $regex + ['priority' => 1]);
        $this->addRow(3, '^/retour-c/(\d+)$', '/digits', null, $regex);
        $this->addRow(4, '^/retour-c/(\D+)$', '/letters', null, $regex);

        $this->assertSame(4, Plugin::$plugin->retourImporter->import()->insertedCount);
        $this->assertSame('/special', $this->resolve('/retour-p/special'));
        $this->assertSame('/general/x?a=1', $this->resolve('/retour-p/x?a=1'));
        $this->assertSame('/general/', $this->resolve('/retour-p'));
        $this->assertSame('/digits', $this->resolve('/retour-c/5'));
        $this->assertSame('/letters', $this->resolve('/retour-c/x'));
    }

    public function testSecondImportAddsNothing(): void
    {
        $this->addRow(1, '/retour-twice', '/dest', null);

        $this->assertSame(1, Plugin::$plugin->retourImporter->import()->insertedCount);
        $this->assertSame(0, Plugin::$plugin->retourImporter->import()->insertedCount);
        $this->assertSame(1, $this->importedCount());
    }

    public function testDryRunSavesNothing(): void
    {
        $this->addRow(1, '/retour-dry', '/dest', null);
        $this->addRow(2, '/retour-bad', 'javascript:alert(1)', null);

        $result = Plugin::$plugin->retourImporter->import(dryRun: true);

        $this->assertSame(1, $result->insertedCount);
        $this->assertCount(1, $result->skipped);
        $this->assertSame(0, $this->importedCount());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function addRow(int $id, string $source, string $target, ?int $siteId, array $attributes = []): void
    {
        Craft::$app->getDb()->createCommand()->insert(RetourImporter::TABLE, $attributes + [
            'id' => $id,
            'siteId' => $siteId,
            'enabled' => true,
            'priority' => 5,
            'redirectSrcUrlParsed' => $source,
            'redirectSrcMatch' => 'pathonly',
            'redirectMatchType' => 'exactmatch',
            'redirectDestUrl' => $target,
            'redirectHttpCode' => 301,
        ])->execute();
    }

    private function resolve(string $uri): ?string
    {
        return Plugin::$plugin->redirects->findRedirect($this->siteId(), $uri)?->resolvedTarget;
    }

    private function importedCount(): int
    {
        return (int) RedirectElement::find()
            ->siteId($this->siteId())
            ->status(null)
            ->andWhere(['beacon_redirects.source' => RedirectSource::RetourImport->value])
            ->count();
    }

    private function siteId(): int
    {
        return (int) Craft::$app->getSites()->getPrimarySite()->id;
    }
}
