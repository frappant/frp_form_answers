<?php

declare(strict_types=1);

namespace Frappant\FrpFormAnswers\Tests\Functional\Controller;

use Frappant\FrpFormAnswers\Domain\Model\FormEntryDemand;
use Frappant\FrpFormAnswers\Domain\Repository\FormEntryRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Http\RouteDispatcher;
use TYPO3\CMS\Backend\Middleware\BackendModuleValidator;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Extbase\Mvc\Controller\MvcPropertyMappingConfigurationService;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * An editor may only see, export and delete the entries of pages they have
 * access to. The backend checks an integer "id" of the request and nothing
 * else, so the module has to take care of everything that leads to an entry.
 *
 * The requests pass the module validation and the route dispatcher of the
 * backend, so that the tests see what a real request sees.
 *
 * Page tree of the fixture, the editor is mounted on page 10:
 *
 *   1 Site
 *   |- 10 Editor tree
 *   |  |- 11 Editor subpage
 *   |  |- 12 No show permission for the editor
 *   |  `- 13 Deleted page
 *   `- 20 Foreign tree
 *      `- 21 Foreign subpage
 */
final class FormEntryControllerAccessTest extends FunctionalTestCase
{
    private const ADMIN = 1;
    private const EDITOR = 2;

    private const TABLE = 'tx_frpformanswers_domain_model_formentry';
    private const MODULE = 'web_FrpFormAnswersFormanswers';

    protected array $coreExtensionsToLoad = ['extbase', 'fluid', 'frontend', 'form'];

    protected array $testExtensionsToLoad = ['frappant/frp-form-answers'];

    /**
     * The shipped template of the show action does not render. The tests use
     * one that does, like an installation with its own templates. The page
     * TSconfig in the fixture sets it for the module, this for Extbase.
     */
    protected array $configurationToUseInTestInstance = [
        'FE' => [
            'defaultTypoScript_setup' => 'module.tx_frpformanswers.view.templateRootPaths.30 = EXT:frp_form_answers/Tests/Functional/Controller/Fixtures/TemplateOverride/Templates/',
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/PageAccess.csv');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function accessibleEntries(): array
    {
        return [
            'on the mounted page' => [1],
            'on a subpage of the mount' => [2],
        ];
    }

    /**
     * @return array<string, array{int}>
     */
    public static function inaccessibleEntries(): array
    {
        return [
            'on a page without show permission' => [3],
            'on a deleted page' => [4],
            'on a page outside the mount' => [5],
            'on a subpage outside the mount' => [6],
            'on the root level' => [7],
        ];
    }

    /**
     * The backend lets all of these pass, and all of them end up as the uid
     * of a page the editor has no access to. It stops a plain "20" itself.
     *
     * @return array<string, array{mixed}>
     */
    public static function inaccessiblePageIds(): array
    {
        return [
            'uid followed by a letter' => ['20x'],
            'uid with a leading zero' => ['020'],
            'uid with a leading space' => [' 20'],
            'array, cast to 1' => [['x']],
        ];
    }

    #[Test]
    public function editorSeesTheirPageInTheOverview(): void
    {
        $this->logIn(self::EDITOR);

        $body = (string)$this->request('list', ['id' => 10])->getBody();

        self::assertStringContainsString('<h2 class="panel-title mb-0">contact</h2>', $body);
        self::assertStringContainsString('Editor subpage (11)', $body);
        self::assertStringNotContainsString('No show permission', $body);
    }

    #[Test]
    public function editorSeesOnlyTheirPagesInTheOverviewWithoutAPage(): void
    {
        $this->logIn(self::EDITOR);

        $body = (string)$this->request('list')->getBody();

        self::assertStringContainsString('Editor tree (10)', $body);
        self::assertStringContainsString('Editor subpage (11)', $body);
        self::assertStringNotContainsString('rootform', $body);
        self::assertStringNotContainsString('foreign', $body);
    }

    #[Test]
    #[DataProvider('inaccessiblePageIds')]
    public function editorIsRefusedOnAnInaccessiblePage(mixed $id): void
    {
        $this->logIn(self::EDITOR);

        foreach (['list', 'prepareRemove', 'prepareExport'] as $action) {
            self::assertSame(403, $this->request($action, ['id' => $id])->getStatusCode(), $action);
        }
    }

    #[Test]
    #[DataProvider('accessibleEntries')]
    public function editorCanShowAnEntryInsideTheirMount(int $uid): void
    {
        $this->logIn(self::EDITOR);

        $response = $this->request('show', ['id' => 10, 'formEntry' => $uid]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('allowed-', (string)$response->getBody());
    }

    #[Test]
    #[DataProvider('inaccessibleEntries')]
    public function editorCannotShowAnEntryOutsideTheirMount(int $uid): void
    {
        $this->logIn(self::EDITOR);

        $response = $this->request('show', ['id' => 10, 'formEntry' => $uid]);

        self::assertStringNotContainsString('secret-', (string)$response->getBody());
        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    #[DataProvider('accessibleEntries')]
    public function editorCanRemoveAnEntryInsideTheirMount(int $uid): void
    {
        $this->logIn(self::EDITOR);

        $this->request('removeEntry', ['uid' => $uid, 'pid' => 10]);

        self::assertSame([$uid], $this->changedEntries('deleted'));
    }

    #[Test]
    #[DataProvider('inaccessibleEntries')]
    public function editorCannotRemoveAnEntryOutsideTheirMount(int $uid): void
    {
        $this->logIn(self::EDITOR);

        // The pid in the request is one the editor has access to, the entry
        // is not on it
        $response = $this->request('removeEntry', ['uid' => $uid, 'pid' => 10]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $this->changedEntries('deleted'));
    }

    #[Test]
    public function editorCanRemoveTheEntriesOfAFormOnTheirPage(): void
    {
        $this->logIn(self::EDITOR);

        $this->request('deleteFormname', ['id' => 10, 'formName' => 'contact']);

        self::assertSame([1], $this->changedEntries('deleted'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function inaccessiblePageIdsIncludingRoot(): array
    {
        return self::inaccessiblePageIds() + ['root level' => ['0']];
    }

    #[Test]
    #[DataProvider('inaccessiblePageIdsIncludingRoot')]
    public function editorCannotRemoveTheEntriesOfAFormOnAnInaccessiblePage(mixed $id): void
    {
        $this->logIn(self::EDITOR);

        foreach (['contact', 'foreign', 'rootform'] as $formName) {
            $response = $this->request('deleteFormname', ['id' => $id, 'formName' => $formName]);
            self::assertSame(403, $response->getStatusCode());
        }

        self::assertSame([], $this->changedEntries('deleted'));
    }

    #[Test]
    public function editorCanPurgeTheRemovedEntriesOfTheirPage(): void
    {
        $this->logIn(self::EDITOR);

        self::assertStringContainsString('remove', (string)$this->request('prepareRemove', ['id' => 10])->getBody());
        $this->request('remove', ['id' => 10]);

        self::assertSame([9, 10], $this->removedEntries());
    }

    #[Test]
    #[DataProvider('inaccessiblePageIdsIncludingRoot')]
    public function editorCannotPurgeTheRemovedEntriesOfAnInaccessiblePage(mixed $id): void
    {
        $this->logIn(self::EDITOR);

        self::assertSame(403, $this->request('remove', ['id' => $id])->getStatusCode());
        self::assertSame([8, 9, 10], $this->removedEntries());
    }

    #[Test]
    public function editorIsNotToldHowManyEntriesWereRemovedOnTheRootLevel(): void
    {
        $this->logIn(self::EDITOR);

        self::assertStringNotContainsString(
            'FormEntry/remove?',
            (string)$this->request('prepareRemove')->getBody(),
        );
    }

    #[Test]
    public function editorExportsOnlyAccessiblePagesWhenTheyExportAllPages(): void
    {
        $this->logIn(self::EDITOR);

        $response = $this->export(['id' => 10], true);

        self::assertSame(['allowed-10', 'allowed-11'], $this->exportedValues($response));
        self::assertSame([1, 2], $this->changedEntries('exported'));
    }

    #[Test]
    public function editorExportsOnlyTheRequestedPage(): void
    {
        $this->logIn(self::EDITOR);

        $response = $this->export(['id' => 10], false);

        self::assertSame(['allowed-10'], $this->exportedValues($response));
        self::assertSame([1], $this->changedEntries('exported'));
    }

    #[Test]
    #[DataProvider('inaccessiblePageIds')]
    public function editorCannotExportAnInaccessiblePage(mixed $id): void
    {
        $this->logIn(self::EDITOR);

        self::assertSame(403, $this->export(['id' => $id], false)->getStatusCode());
        self::assertSame([], $this->changedEntries('exported'));
    }

    #[Test]
    public function editorCannotExportTheRootLevel(): void
    {
        $this->logIn(self::EDITOR);

        $response = $this->export([], false);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $this->exportedValues($response));
        self::assertSame([], $this->changedEntries('exported'));
    }

    #[Test]
    public function editorWithoutAnyAccessibleEntryExportsNothing(): void
    {
        $this->getConnectionPool()->getConnectionForTable(self::TABLE)->delete(self::TABLE, ['pid' => 10]);
        $this->getConnectionPool()->getConnectionForTable(self::TABLE)->delete(self::TABLE, ['pid' => 11]);
        $this->logIn(self::EDITOR);

        $response = $this->export(['id' => 10], true);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $this->exportedValues($response));
        self::assertSame([], $this->changedEntries('exported'));
    }

    #[Test]
    public function adminExportsEveryPage(): void
    {
        $this->logIn(self::ADMIN);

        $response = $this->export(['id' => 10], true);

        self::assertSame(
            ['allowed-10', 'allowed-11', 'secret-12', 'secret-13', 'secret-20', 'secret-21', 'secret-0'],
            $this->exportedValues($response),
        );
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $this->changedEntries('exported'));
    }

    #[Test]
    public function adminExportsTheRootLevel(): void
    {
        $this->logIn(self::ADMIN);

        self::assertSame(['secret-0'], $this->exportedValues($this->export([], false)));
    }

    #[Test]
    #[DataProvider('inaccessibleEntries')]
    public function adminCanShowEveryEntry(int $uid): void
    {
        $this->logIn(self::ADMIN);

        $response = $this->request('show', ['id' => 10, 'formEntry' => $uid]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('secret-', (string)$response->getBody());
    }

    #[Test]
    #[DataProvider('inaccessibleEntries')]
    public function adminCanRemoveEveryEntry(int $uid): void
    {
        $this->logIn(self::ADMIN);

        $this->request('removeEntry', ['uid' => $uid, 'pid' => 10]);

        self::assertSame([$uid], $this->changedEntries('deleted'));
    }

    #[Test]
    public function adminCanListAndPurgeTheRootLevel(): void
    {
        $this->logIn(self::ADMIN);

        self::assertStringContainsString('rootform', (string)$this->request('list')->getBody());
        $this->request('deleteFormname', ['id' => 0, 'formName' => 'rootform']);
        self::assertSame([7], $this->changedEntries('deleted'));
        $this->request('remove', ['id' => 0]);
        self::assertSame([8, 9], $this->removedEntries());
    }

    /**
     * The notification mail runs on the command line and covers the whole
     * site. It must not depend on who happens to be logged in.
     */
    #[Test]
    public function demandWithoutPageRestrictionFindsEveryPage(): void
    {
        $this->logIn(self::EDITOR);
        $demand = new FormEntryDemand();
        $demand->setAllPids(true);

        self::assertCount(7, $this->get(FormEntryRepository::class)->findByDemand($demand));
    }

    private function logIn(int $userUid): void
    {
        $backendUser = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
    }

    /**
     * Entries that were untouched in the fixture and carry the flag now.
     *
     * @return list<int>
     */
    private function changedEntries(string $flag): array
    {
        return array_values(array_filter($this->entriesWith($flag), static fn(int $uid): bool => $uid <= 7));
    }

    /**
     * Entries of the fixture that wait for their permanent removal.
     *
     * @return list<int>
     */
    private function removedEntries(): array
    {
        return array_values(array_filter($this->entriesWith('deleted'), static fn(int $uid): bool => $uid > 7));
    }

    /**
     * @return list<int>
     */
    private function entriesWith(string $flag): array
    {
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();

        return array_map(intval(...), $queryBuilder
            ->select('uid')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq($flag, 1))
            ->orderBy('uid')
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /**
     * Submits the form of the export screen.
     *
     * @param array<string, mixed> $queryParams
     */
    private function export(array $queryParams, bool $allPages): ResponseInterface
    {
        $demand = [
            'selectAll' => '1',
            'uidLabel' => 'uid',
            'fileName' => 'export',
            'charset' => 'UTF-8',
            'delimiter' => 'semikolon',
            'enclosure' => 'double',
        ];
        $fields = array_map(static fn(string $name): string => 'formEntryDemand[' . $name . ']', array_keys($demand));

        return $this->request('export', $queryParams, [
            '__trustedProperties' => $this->get(MvcPropertyMappingConfigurationService::class)
                ->generateTrustedPropertiesToken([...$fields, 'allPids', 'format']),
            'formEntryDemand' => $demand,
            'allPids' => $allPages ? '1' : '0',
            'format' => 'Csv',
        ]);
    }

    /**
     * @return list<string>
     */
    private function exportedValues(ResponseInterface $response): array
    {
        preg_match_all('/(?:allowed|secret|removed)-\d+/', (string)$response->getBody(), $matches);

        return $matches[0];
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed>|null $parsedBody
     */
    private function request(string $action, array $queryParams = [], ?array $parsedBody = null): ResponseInterface
    {
        $uri = $this->get(UriBuilder::class)->buildUriFromRoute(self::MODULE . '.FormEntry_' . $action, $queryParams);
        parse_str($uri->getQuery(), $query);

        $request = (new ServerRequest(
            'https://typo3-testing.local' . $uri,
            $parsedBody === null ? 'GET' : 'POST',
            'php://input',
            [],
            [
                'DOCUMENT_ROOT' => $this->instancePath,
                'HTTP_HOST' => 'typo3-testing.local',
                'HTTPS' => 'on',
                'REMOTE_ADDR' => '127.0.0.1',
                'REQUEST_URI' => (string)$uri,
                'QUERY_STRING' => $uri->getQuery(),
                'SCRIPT_NAME' => '/index.php',
                'SCRIPT_FILENAME' => $this->instancePath . '/index.php',
            ],
        ))
            ->withQueryParams($query)
            ->withParsedBody($parsedBody)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $route = $this->get(Router::class)->matchRequest($request);
        $request = $request
            ->withAttribute('route', $route)
            ->withAttribute('target', $route->getOption('target'));
        $GLOBALS['TYPO3_REQUEST'] = $request;

        $handler = new class ($this->get(RouteDispatcher::class)) implements RequestHandlerInterface {
            public function __construct(private readonly RouteDispatcher $dispatcher) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $GLOBALS['TYPO3_REQUEST'] = $request;

                return $this->dispatcher->dispatch($request);
            }
        };

        try {
            return $this->get(BackendModuleValidator::class)->process($request, $handler);
        } catch (PropagateResponseException $exception) {
            // The backend has a middleware that turns it into the response
            return $exception->getResponse();
        }
    }
}
