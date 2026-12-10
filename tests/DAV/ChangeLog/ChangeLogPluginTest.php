<?php

namespace ESN\DAV\ChangeLog;

use ESN\Utils\Env;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Database;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Sabre\DAV;
use Sabre\HTTP;

class ChangeLogPluginTest extends TestCase
{
    private const USER_ID = '54b64eadf6d7d8e41d263e0f';
    private const OTHER_USER_ID = '54b64eadf6d7d8e41d263e0e';
    private const ADMIN_LOGIN = 'admin';
    private const ADMIN_PASSWORD = 'secret123';

    private Database $database;
    private ChangeLogPluginTestAuthBackend $authBackend;
    private DAV\Server $server;
    private ObjectId $ownedCalendar;
    private ObjectId $sharedCalendar;
    private ObjectId $ownedAddressBook;
    private ObjectId $otherAddressBook;

    protected function setUp(): void
    {
        Env::init(['SABRE_ADMIN_LOGIN' => self::ADMIN_LOGIN, 'SABRE_ADMIN_PASSWORD' => self::ADMIN_PASSWORD]);
        $this->database = (new Client(ESN_MONGO_SABREURI))->selectDatabase(ESN_MONGO_SABREDB . '_change_log_plugin');
        $this->database->drop();

        $this->authBackend = new ChangeLogPluginTestAuthBackend('principals/users/' . self::USER_ID);
        $this->server = new DAV\Server(new DAV\SimpleCollection('root', []));
        ChangeLogPluginTestSapi::$sent = false;
        $this->server->sapi = new ChangeLogPluginTestSapi();
        $this->server->addPlugin(new DAV\Auth\Plugin($this->authBackend));
        $this->server->addPlugin(new ChangeLogPlugin(
            $this->database,
            new ChangeLogPruner($this->database, new Logger('ChangeLogPluginTest', [new NullHandler()])),
            ChangeLogRetention::of(30, 30)
        ));

        $this->ownedCalendar = new ObjectId();
        $this->sharedCalendar = new ObjectId();
        $this->ownedAddressBook = new ObjectId();
        $this->otherAddressBook = new ObjectId();
        $this->database->selectCollection('calendarinstances')->insertMany([
            ['principaluri' => 'principals/users/' . self::USER_ID, 'calendarid' => $this->ownedCalendar, 'access' => 1],
            // Shared with the user: its changes belong to its owner
            ['principaluri' => 'principals/users/' . self::USER_ID, 'calendarid' => $this->sharedCalendar, 'access' => 3],
            ['principaluri' => 'principals/users/' . self::OTHER_USER_ID, 'calendarid' => $this->sharedCalendar, 'access' => 1],
        ]);
        $this->database->selectCollection('addressbooks')->insertMany([
            ['_id' => $this->ownedAddressBook, 'principaluri' => 'principals/users/' . self::USER_ID, 'synctoken' => 3],
            // Not owned by a user, such as a domain address book
            ['_id' => $this->otherAddressBook, 'principaluri' => 'principals/domains/' . self::OTHER_USER_ID, 'synctoken' => 3],
        ]);
        $this->database->selectCollection('calendars')->insertMany([
            ['_id' => $this->ownedCalendar, 'synctoken' => 3],
            ['_id' => $this->sharedCalendar, 'synctoken' => 3],
        ]);
        foreach ([$this->ownedCalendar, $this->sharedCalendar] as $calendarId) {
            $this->givenChanges(ChangeLog::calendars(), $calendarId);
        }
        foreach ([$this->ownedAddressBook, $this->otherAddressBook] as $addressBookId) {
            $this->givenChanges(ChangeLog::addressBooks(), $addressBookId);
        }
    }

    protected function tearDown(): void
    {
        $this->database->drop();
        Env::reset();
    }

    public function testPruneDeletesTheExpiredChangesOfEveryCollection(): void
    {
        $response = $this->request('POST', '/changelogs?action=prune', $this->basic(self::ADMIN_LOGIN, self::ADMIN_PASSWORD));

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(['calendarChangesDeleted' => 2, 'addressBookChangesDeleted' => 2],
            json_decode($response->getBodyAsString(), true));
        foreach ([$this->ownedCalendar, $this->sharedCalendar] as $calendarId) {
            $this->assertSame([2], $this->keptSyncTokens(ChangeLog::calendars(), $calendarId));
        }
        foreach ([$this->ownedAddressBook, $this->otherAddressBook] as $addressBookId) {
            $this->assertSame([2], $this->keptSyncTokens(ChangeLog::addressBooks(), $addressBookId));
        }
        $this->assertTrue(ChangeLogPluginTestSapi::$sent, 'The response must be sent');
    }

    public function testPruneDoesNotNeedADavLogin(): void
    {
        // The admin credentials are no DAV login: the Auth plugin would refuse them
        $this->authBackend->principal = null;

        $response = $this->request('POST', '/changelogs?action=prune', $this->basic(self::ADMIN_LOGIN, self::ADMIN_PASSWORD));

        $this->assertSame(200, $response->getStatus());
    }

    public static function refusedCredentials(): array
    {
        return [
            'none' => [null],
            'wrong password' => ['Basic ' . base64_encode(self::ADMIN_LOGIN . ':wrong')],
            'wrong login' => ['Basic ' . base64_encode('other:' . self::ADMIN_PASSWORD)],
            'impersonation' => ['Basic ' . base64_encode(self::ADMIN_LOGIN . '&bob@example.com:' . self::ADMIN_PASSWORD)],
            'a user' => ['Basic ' . base64_encode('bob@example.com:password')],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedCredentials')]
    public function testPruneNeedsTheAdminCredentials(?string $authorization): void
    {
        $response = $this->request('POST', '/changelogs?action=prune', $authorization);

        $this->assertSame(401, $response->getStatus());
        $this->assertStringStartsWith('Basic', (string) $response->getHeader('WWW-Authenticate'));
        $this->assertSame([1, 2], $this->keptSyncTokens(ChangeLog::calendars(), $this->ownedCalendar));
    }

    public function testPruneIsForbiddenWithoutConfiguredAdminCredentials(): void
    {
        Env::init(['SABRE_ADMIN_LOGIN' => self::ADMIN_LOGIN]);
        if (Env::getString('SABRE_ADMIN_PASSWORD') !== null) {
            $this->markTestSkipped('SABRE_ADMIN_PASSWORD is set in the process environment');
        }

        $response = $this->request('POST', '/changelogs?action=prune', $this->basic(self::ADMIN_LOGIN, ''));

        $this->assertSame(403, $response->getStatus());
        $this->assertSame([1, 2], $this->keptSyncTokens(ChangeLog::calendars(), $this->ownedCalendar));
    }

    public function testPruneNeedsThePruneAction(): void
    {
        $admin = $this->basic(self::ADMIN_LOGIN, self::ADMIN_PASSWORD);

        $this->assertSame(400, $this->request('POST', '/changelogs?action=clear', $admin)->getStatus());
        $this->assertSame(400, $this->request('POST', '/changelogs', $admin)->getStatus());
        $this->assertSame([1, 2], $this->keptSyncTokens(ChangeLog::calendars(), $this->ownedCalendar));
    }

    public function testDeleteDeletesEveryChangeOfTheCollectionsTheUserOwns(): void
    {
        $response = $this->request('DELETE', '/changelogs/' . self::USER_ID);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(['calendarChangesDeleted' => 2, 'addressBookChangesDeleted' => 2],
            json_decode($response->getBodyAsString(), true));
        $this->assertSame([], $this->keptSyncTokens(ChangeLog::calendars(), $this->ownedCalendar));
        $this->assertSame([1, 2], $this->keptSyncTokens(ChangeLog::calendars(), $this->sharedCalendar));
        $this->assertSame([], $this->keptSyncTokens(ChangeLog::addressBooks(), $this->ownedAddressBook));
        $this->assertSame([1, 2], $this->keptSyncTokens(ChangeLog::addressBooks(), $this->otherAddressBook));
    }

    public function testDeleteOfAnotherUserIsForbidden(): void
    {
        $this->assertSame(403, $this->request('DELETE', '/changelogs/' . self::OTHER_USER_ID)->getStatus());
        $this->assertSame([1, 2], $this->keptSyncTokens(ChangeLog::calendars(), $this->sharedCalendar));
    }

    public function testDeleteByATechnicalPrincipalIsForbidden(): void
    {
        $this->authBackend->principal = 'principals/technicalUser';

        $this->assertSame(403, $this->request('DELETE', '/changelogs/' . self::USER_ID)->getStatus());
    }

    public function testDeleteForAUserWithoutCollectionsAnswersZeroes(): void
    {
        $this->authBackend->principal = 'principals/users/aaaaaaaaaaaaaaaaaaaaaaaa';

        $response = $this->request('DELETE', '/changelogs/aaaaaaaaaaaaaaaaaaaaaaaa');

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(['calendarChangesDeleted' => 0, 'addressBookChangesDeleted' => 0],
            json_decode($response->getBodyAsString(), true));
    }

    public function testOtherPathsAreLeftToOtherPlugins(): void
    {
        $this->assertSame(404, $this->request('DELETE', '/changelogs/' . self::USER_ID . '/nested')->getStatus());
        $this->assertSame(404, $this->request('DELETE', '/changelogs')->getStatus());
    }

    private function basic(string $login, string $password): string
    {
        return 'Basic ' . base64_encode($login . ':' . $password);
    }

    private function request(string $method, string $url, ?string $authorization = null): HTTP\ResponseInterface
    {
        $request = new HTTP\Request($method, $url, $authorization === null ? [] : ['Authorization' => $authorization]);
        $response = new HTTP\Response();
        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;
        try {
            $this->server->invokeMethod($request, $response, false);
        } catch (DAV\Exception $error) {
            // As Server::exec() answers it
            $response->setStatus($error->getHTTPCode());
        }
        return $response;
    }

    /**
     * Token 1 is past the retention, token 2 is not.
     */
    private function givenChanges(ChangeLog $changeLog, ObjectId $ownerId): void
    {
        $this->database->selectCollection($changeLog->changesCollection)->insertMany([
            [$changeLog->ownerField => $ownerId, 'uri' => 'a', 'synctoken' => 1, 'operation' => 1,
                'date' => new UTCDateTime((time() - 100 * 86400) * 1000)],
            [$changeLog->ownerField => $ownerId, 'uri' => 'b', 'synctoken' => 2, 'operation' => 1,
                'date' => new UTCDateTime((time() - 86400) * 1000)],
        ]);
    }

    private function keptSyncTokens(ChangeLog $changeLog, ObjectId $ownerId): array
    {
        $changes = $this->database->selectCollection($changeLog->changesCollection)->find(
            [$changeLog->ownerField => $ownerId],
            ['sort' => ['synctoken' => 1]]
        );
        return array_map(fn ($change) => $change['synctoken'], iterator_to_array($changes, false));
    }
}

class ChangeLogPluginTestAuthBackend implements DAV\Auth\Backend\BackendInterface
{
    public function __construct(public ?string $principal)
    {
    }

    public function check(HTTP\RequestInterface $request, HTTP\ResponseInterface $response)
    {
        return $this->principal === null ? [false, 'No principal'] : [true, $this->principal];
    }

    public function challenge(HTTP\RequestInterface $request, HTTP\ResponseInterface $response)
    {
    }
}

class ChangeLogPluginTestSapi extends HTTP\Sapi
{
    public static bool $sent = false;

    public static function sendResponse(HTTP\ResponseInterface $response)
    {
        self::$sent = true;
    }
}
