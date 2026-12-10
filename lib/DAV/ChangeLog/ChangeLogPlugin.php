<?php

namespace ESN\DAV\ChangeLog;

use ESN\Utils\Env;
use MongoDB\Database;
use Sabre\DAV;
use Sabre\DAV\Sharing\Plugin as SharingPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Cleans up the sync change logs:
 *
 * - `POST /changelogs?action=prune` deletes the changes older than their retention, of every calendar and address
 *   book. Only the admin credentials (SABRE_ADMIN_LOGIN, SABRE_ADMIN_PASSWORD) are accepted, without impersonation.
 * - `DELETE /changelogs/{userId}` deletes all the changes of the calendars and address books the user owns, upon the
 *   deletion of the user data. Only the user can, typically through the admin impersonation of the side service.
 *
 * Both answer the number of changes deleted. Pruning raises the `prunedsynctoken` watermark, so clients holding a
 * pruned token resync in full.
 */
class ChangeLogPlugin extends DAV\ServerPlugin
{
    private const PRUNE_PATH = 'changelogs';
    private const USER_PATH_PATTERN = '#^changelogs/([^/]+)$#';
    private const USER_PRINCIPAL_PREFIX = 'principals/users/';

    private DAV\Server $server;

    public function __construct(
        private readonly Database $database,
        private readonly ChangeLogPruner $pruner,
        private readonly ChangeLogRetention $retention
    ) {
    }

    public function getPluginName()
    {
        return 'changelog';
    }

    public function initialize(DAV\Server $server)
    {
        $this->server = $server;
        // Before the Auth plugin (10): the admin credentials alone are no DAV login
        $server->on('beforeMethod:POST', [$this, 'prune'], 5);
        // Before the core and the JSON plugins, which would look the path up in the tree
        $server->on('method:DELETE', [$this, 'clearUser'], 50);
    }

    public function prune(RequestInterface $request, ResponseInterface $response)
    {
        if ($request->getPath() !== self::PRUNE_PATH) {
            return true;
        }
        $this->assertAdminCredentials($request, $response);
        if (($request->getQueryParameters()['action'] ?? null) !== 'prune') {
            throw new DAV\Exception\BadRequest("Expected 'action=prune'");
        }

        $this->respond($response, [
            'calendarChangesDeleted' => $this->pruner->prune(ChangeLog::calendars(), $this->retention->calendarsInDays),
            'addressBookChangesDeleted' => $this->pruner->prune(ChangeLog::addressBooks(), $this->retention->addressBooksInDays),
        ]);
        // The request ends here: the Auth plugin would refuse the admin credentials
        $this->server->sapi->sendResponse($response);
        return false;
    }

    public function clearUser(RequestInterface $request, ResponseInterface $response)
    {
        if (!preg_match(self::USER_PATH_PATTERN, $request->getPath(), $matches)) {
            return true;
        }
        $principalUri = self::USER_PRINCIPAL_PREFIX . $matches[1];
        $currentPrincipal = $this->server->getPlugin('auth')->getCurrentPrincipal();
        if ($currentPrincipal === null) {
            throw new DAV\Exception\NotAuthenticated('Authentication required');
        }
        if ($currentPrincipal !== $principalUri) {
            throw new DAV\Exception\Forbidden('Only the user can delete their change logs');
        }

        $this->respond($response, [
            'calendarChangesDeleted' => $this->pruner->clearOwners(ChangeLog::calendars(), $this->ownedCalendarIds($principalUri)),
            'addressBookChangesDeleted' => $this->pruner->clearOwners(ChangeLog::addressBooks(), $this->ownedAddressBookIds($principalUri)),
        ]);
        return false;
    }

    private function assertAdminCredentials(RequestInterface $request, ResponseInterface $response): void
    {
        $adminLogin = Env::getString('SABRE_ADMIN_LOGIN');
        $adminPassword = Env::getString('SABRE_ADMIN_PASSWORD');
        if (!$adminLogin || !$adminPassword) {
            throw new DAV\Exception\Forbidden('SABRE_ADMIN_LOGIN and SABRE_ADMIN_PASSWORD are not set');
        }

        $basic = new \Sabre\HTTP\Auth\Basic('ESN', $request, $response);
        $credentials = $basic->getCredentials();
        if ($credentials === null
            || !hash_equals($adminLogin, $credentials[0])
            || !hash_equals($adminPassword, $credentials[1])) {
            $basic->requireLogin();
            throw new DAV\Exception\NotAuthenticated('The admin credentials are required');
        }
    }

    private function respond(ResponseInterface $response, array $body): void
    {
        $response->setStatus(200);
        $response->setHeader('Content-Type', 'application/json; charset=utf-8');
        $response->setBody(json_encode($body));
    }

    private function ownedCalendarIds(string $principalUri): array
    {
        return $this->database->selectCollection('calendarinstances')->distinct('calendarid', [
            'principaluri' => $principalUri,
            'access' => SharingPlugin::ACCESS_SHAREDOWNER,
        ]);
    }

    private function ownedAddressBookIds(string $principalUri): array
    {
        return $this->database->selectCollection('addressbooks')->distinct('_id', ['principaluri' => $principalUri]);
    }
}
