<?php

/*
 * Copyright (c) 2026 Netresearch DTT GmbH
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * This file is part of the package netresearch/contexts.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Netresearch\Contexts\Tests\Functional;

use Netresearch\Contexts\Context\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use UnexpectedValueException;

/**
 * Context visibility is stored by DataHandlerService, which takes the
 * settings out of the submitted record before DataHandler checks fields.
 * These tests run a real DataHandler with non-admin editors and check that
 * the settings follow the same rules as every other field: an exclude field
 * needs the editor's permission, and the settings belong to the record they
 * were submitted with. Context records themselves are admin-only (TCA
 * "adminOnly"), so their default settings are not reachable by editors.
 */
final class ContextSettingsPermissionTest extends FunctionalTestCase
{
    private const ADMINISTRATOR = 1;

    private const EDITOR_WITHOUT_CONTEXT_FIELDS = 2;

    private const EDITOR_WITH_CONTEXT_FIELDS = 3;

    protected array $testExtensionsToLoad = [
        'netresearch/contexts',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Container::reset();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/ContextSettingsPermissions.csv');
    }

    protected function tearDown(): void
    {
        Container::reset();
        unset($GLOBALS['LANG']);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function submittedFlatValues(): iterable
    {
        yield 'nothing' => [[]];
        yield 'the stored value' => [['tx_contexts_disable' => '11']];
        yield 'an empty value' => [['tx_contexts_disable' => '']];
        yield 'another value' => [['tx_contexts_disable' => '12', 'tx_contexts_enable' => '12']];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function flatColumns(): iterable
    {
        foreach (['tx_contexts_enable', 'tx_contexts_disable', 'tx_contexts_nav_enable', 'tx_contexts_nav_disable'] as $column) {
            yield $column => [$column];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function commandIdsThatAreNoUid(): iterable
    {
        foreach (['NEW', 'NEW1', '1.0', '01', ' 1', '+1', '1abc'] as $id) {
            yield '"' . $id . '"' => [$id];
        }
    }

    #[Test]
    public function recordSettingsAreIgnoredWithoutPermissionForTheField(): void
    {
        $dataHandler = $this->runDataMap(self::EDITOR_WITHOUT_CONTEXT_FIELDS, [
            'pages' => [
                1 => [
                    'title' => 'Edited page',
                    'tx_contexts_settings' => [11 => ['tx_contexts' => '0', 'tx_contexts_nav' => '']],
                ],
            ],
        ]);

        self::assertSame([], $dataHandler->errorLog);
        $page = $this->fetchPage(1);
        self::assertSame('Edited page', $page['title'], 'Precondition: the editor may edit the page itself');
        self::assertSame('', $page['tx_contexts_disable']);
        self::assertSame(0, $this->countSettingRows());
    }

    #[Test]
    public function recordSettingsAreStoredWithPermissionForTheField(): void
    {
        $this->runDataMap(self::EDITOR_WITH_CONTEXT_FIELDS, [
            'pages' => [
                1 => [
                    'tx_contexts_settings' => [11 => ['tx_contexts' => '0', 'tx_contexts_nav' => '']],
                ],
            ],
        ]);

        self::assertSame('11', $this->fetchPage(1)['tx_contexts_disable']);
    }

    #[Test]
    #[DataProvider('flatColumns')]
    public function flatColumnIsIgnoredWithoutPermissionForTheField(string $column): void
    {
        $dataHandler = $this->runDataMap(self::EDITOR_WITHOUT_CONTEXT_FIELDS, [
            'pages' => [
                1 => ['title' => 'Edited page', $column => '11'],
            ],
        ]);

        self::assertSame([], $dataHandler->errorLog);
        $page = $this->fetchPage(1);
        self::assertSame('Edited page', $page['title'], 'Precondition: the editor may edit the page itself');
        self::assertSame('', $page[$column]);
    }

    #[Test]
    #[DataProvider('flatColumns')]
    public function flatColumnIsStoredWithPermissionForTheField(string $column): void
    {
        $this->runDataMap(self::EDITOR_WITH_CONTEXT_FIELDS, ['pages' => [1 => [$column => '11']]]);

        self::assertSame('11', $this->fetchPage(1)[$column]);
    }

    #[Test]
    #[DataProvider('flatColumns')]
    public function flatColumnIsStoredForAnAdministrator(string $column): void
    {
        $this->runDataMap(self::ADMINISTRATOR, ['pages' => [1 => [$column => '11']]]);

        self::assertSame('11', $this->fetchPage(1)[$column]);
    }

    /**
     * @param array<string, string> $submitted
     */
    #[Test]
    #[DataProvider('submittedFlatValues')]
    public function storedFlatColumnStaysWhenAnEditorWithoutPermissionSavesTheRecord(array $submitted): void
    {
        $this->restrictPage(1);

        $dataHandler = $this->runDataMap(self::EDITOR_WITHOUT_CONTEXT_FIELDS, [
            'pages' => [1 => ['title' => 'Edited page', ...$submitted]],
        ]);

        self::assertSame([], $dataHandler->errorLog);
        $page = $this->fetchPage(1);
        self::assertSame('Edited page', $page['title']);
        self::assertSame('11', $page['tx_contexts_disable']);
        self::assertSame('', $page['tx_contexts_enable']);
    }

    #[Test]
    public function newRecordOfAnEditorWithoutPermissionHasNoSubmittedFlatColumn(): void
    {
        $dataHandler = $this->runDataMap(self::EDITOR_WITHOUT_CONTEXT_FIELDS, [
            'pages' => ['NEW1' => ['pid' => 1, 'sys_language_uid' => 0, 'title' => 'New page', 'tx_contexts_disable' => '11']],
        ]);

        self::assertSame([], $dataHandler->errorLog);
        $page = $this->fetchPage((int) $dataHandler->substNEWwithIDs['NEW1']);
        self::assertSame('New page', $page['title']);
        self::assertEmpty($page['tx_contexts_disable']);
    }

    #[Test]
    public function copyOfAnEditorWithoutPermissionKeepsTheValueOfTheSource(): void
    {
        $this->restrictPage(3);

        $copy = $this->copiedPage($this->runCommandMap(['copy' => 1]));

        self::assertSame('11', $copy['tx_contexts_disable']);
    }

    #[Test]
    public function copyWithUpdateValuesOfAnEditorWithoutPermissionKeepsTheValueOfTheSource(): void
    {
        $this->restrictPage(3);

        $copy = $this->copiedPage($this->runCommandMap(['copy' => [
            'action' => 'paste',
            'target' => 1,
            'update' => ['title' => 'Pasted page', 'tx_contexts_disable' => '', 'tx_contexts_enable' => '12'],
        ]]));

        self::assertSame('Pasted page', $copy['title'], 'Precondition: TYPO3 applies the update values');
        self::assertSame('11', $copy['tx_contexts_disable']);
        self::assertSame('', $copy['tx_contexts_enable']);
    }

    /**
     * TYPO3 12.4 creates a record for the update values of a command whose id
     * is no uid. TYPO3 13.4 refuses such a command.
     */
    #[Test]
    #[DataProvider('commandIdsThatAreNoUid')]
    public function updateValuesForAnIdThatIsNoUidDoNotSetAFlatColumn(string $id): void
    {
        $backendUser = $this->setUpBackendUser(self::EDITOR_WITHOUT_CONTEXT_FIELDS);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);

        try {
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start([], ['pages' => [$id => ['move' => [
                'action' => 'paste',
                'target' => 1,
                'update' => ['pid' => 1, 'sys_language_uid' => 0, 'title' => 'Moved page', 'tx_contexts_disable' => '4711'],
            ]]]], $backendUser);
            $dataHandler->process_cmdmap();
        } catch (UnexpectedValueException $exception) {
            self::assertSame(1708586979, $exception->getCode());
        }

        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll();
        $pages = $queryBuilder
            ->count('uid')
            ->from('pages')
            ->where($queryBuilder->expr()->eq('tx_contexts_disable', $queryBuilder->createNamedParameter('4711')))
            ->executeQuery()
            ->fetchOne();
        self::assertSame(0, $pages);
    }

    #[Test]
    public function translationOfAnEditorWithoutPermissionIsTheOneOfAnAdministrator(): void
    {
        $this->restrictPage(3);
        $this->writeSiteWithTwoLanguages();

        $byEditor = $this->copiedPage($this->runCommandMap(['localize' => 1]));
        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('pages')
            ->delete('pages', ['uid' => $byEditor['uid']]);
        $byAdministrator = $this->copiedPage($this->runCommandMap(['localize' => 1], self::ADMINISTRATOR));

        self::assertSame(1, (int) $byEditor['sys_language_uid']);
        self::assertSame($byAdministrator['tx_contexts_disable'], $byEditor['tx_contexts_disable']);
    }

    #[Test]
    public function settingsOfARecordTheEditorMayNotChangeStayWithThatRecord(): void
    {
        // Page 2 is locked for the editor, so DataHandler skips it after the
        // hook has already read its settings. Page 1 carries no settings.
        $dataHandler = $this->runDataMap(self::EDITOR_WITH_CONTEXT_FIELDS, [
            'pages' => [
                2 => [
                    'tx_contexts_settings' => [11 => ['tx_contexts' => '0', 'tx_contexts_nav' => '0']],
                ],
                1 => [
                    'title' => 'Edited page',
                ],
            ],
        ]);

        self::assertNotSame([], $dataHandler->errorLog, 'Precondition: page 2 must be refused');
        $page = $this->fetchPage(1);
        self::assertSame('Edited page', $page['title']);
        self::assertSame('', $page['tx_contexts_disable']);
        self::assertSame('', $page['tx_contexts_nav_disable']);
        self::assertSame('', $this->fetchPage(2)['tx_contexts_disable']);
    }

    /**
     * @param array<string, array<int|string, array<string, mixed>>> $dataMap
     */
    private function runDataMap(int $backendUserUid, array $dataMap): DataHandler
    {
        $backendUser = $this->setUpBackendUser($backendUserUid);
        // DataHandler on TYPO3 12.4 needs a language service for its messages.
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)
            ->createFromUserPreferences($backendUser);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($dataMap, [], $backendUser);
        $dataHandler->process_datamap();

        return $dataHandler;
    }

    /**
     * @param array<string, mixed> $command
     */
    private function runCommandMap(array $command, int $backendUserUid = self::EDITOR_WITHOUT_CONTEXT_FIELDS): DataHandler
    {
        $backendUser = $this->setUpBackendUser($backendUserUid);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['pages' => [3 => $command]], $backendUser);
        $dataHandler->process_cmdmap();

        self::assertSame([], $dataHandler->errorLog);

        return $dataHandler;
    }

    /**
     * @return array<string, mixed>
     */
    private function copiedPage(DataHandler $dataHandler): array
    {
        $uid = (int) ($dataHandler->copyMappingArray_merged['pages'][3] ?? 0);
        self::assertGreaterThan(0, $uid, 'Precondition: the page is copied');

        return $this->fetchPage($uid);
    }

    private function restrictPage(int $uid): void
    {
        GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('pages')
            ->update('pages', ['tx_contexts_disable' => '11'], ['uid' => $uid]);
    }

    private function writeSiteWithTwoLanguages(): void
    {
        $language = static fn(int $id, string $title, string $base): array => [
            'languageId' => $id, 'title' => $title, 'base' => $base, 'locale' => 'en_US.UTF-8', 'enabled' => true,
        ];
        $path = $this->instancePath . '/typo3conf/sites/main';
        GeneralUtility::mkdir_deep($path);
        GeneralUtility::writeFile($path . '/config.yaml', Yaml::dump([
            'rootPageId' => 1,
            'base' => '/',
            'languages' => [$language(0, 'English', '/'), $language(1, 'German', '/de/')],
        ], 9));
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchPage(int $uid): array
    {
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
        $queryBuilder->getRestrictions()->removeAll();
        $row = $queryBuilder
            ->select('*')
            ->from('pages')
            ->where($queryBuilder->expr()->eq('uid', $uid))
            ->executeQuery()
            ->fetchAssociative();

        self::assertIsArray($row);

        return $row;
    }

    private function countSettingRows(): int
    {
        return (int) GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_contexts_settings')
            ->count('*', 'tx_contexts_settings', ['context_uid' => 11]);
    }
}
