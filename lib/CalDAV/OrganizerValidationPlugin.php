<?php

namespace ESN\CalDAV;

use ESN\DAV\Sharing\Plugin as SharingPlugin;
use ESN\Utils\RepairedNameIndex;
use ESN\Utils\Utils;
use Sabre\CalDAV\ICalendarObject;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Validates organizer authorization on team-calendar writes: PUT through calendarObjectChange, COPY
 * through beforeCopy.
 *
 * A MOVE is left out: an attendee may file an invitation from another organizer in a team calendar,
 * where it keeps receiving that organizer's updates.
 *
 * Authorization to send messages as the organizer is enforced by the scheduling plugin.
 */
class OrganizerValidationPlugin extends ServerPlugin {

    protected $server;

    function initialize(Server $server) {
        $this->server = $server;
        $server->on('calendarObjectChange', [$this, 'calendarObjectChange'], Plugin::PRIORITY_BEFORE_SCHEDULING - 10);
        $server->on('beforeCopy', [$this, 'validateCopiedObjectOrganizer'], 40);
    }

    function getPluginName() {
        return 'caldav-organizer-validation';
    }

    function calendarObjectChange(
        RequestInterface $request,
        ResponseInterface $response,
        VCalendar $vCal,
        $calendarPath,
        &$modified,
        $isNew
    ) {
        if ($request->getMethod() === 'ITIP') {
            return;
        }

        if ($request->getMethod() === 'PUT' && array_key_exists('import', $request->getQueryParameters())) {
            return;
        }

        if (!$this->isTeamCalendarPath($calendarPath)) {
            return;
        }

        $this->validateCalendarOrganizer($vCal, $calendarPath);
    }

    /**
     * Sabre stores the object of a COPY without emitting calendarObjectChange:
     * the source object is checked here instead.
     */
    function validateCopiedObjectOrganizer($sourcePath, $destinationPath) {
        list($destinationCalendarPath,) = \Sabre\Uri\split($destinationPath);
        if (!$destinationCalendarPath || !$this->isTeamCalendarPath($destinationCalendarPath)) {
            return;
        }

        $source = $this->server->tree->getNodeForPath($sourcePath);
        if (!$source instanceof ICalendarObject) {
            return;
        }

        $data = $source->get();
        $calendar = Reader::read(is_resource($data) ? stream_get_contents($data) : $data);
        try {
            if ($calendar instanceof VCalendar) {
                $this->validateCalendarOrganizer($calendar, $destinationCalendarPath);
            }
        } finally {
            $calendar->destroy();
        }
    }

    private function validateCalendarOrganizer(VCalendar $calendar, $calendarPath): void {
        // Sabre's name repair can turn "..ORGANIZER" into an ORGANIZER that select() misses.
        RepairedNameIndex::refresh($calendar);
        $vevents = $calendar->select('VEVENT');
        if (empty($vevents) || ($organizerUri = $this->extractOrganizerUri($vevents)) === null) return;

        $this->validateOrganizerAuthorized($organizerUri, $calendarPath);
    }

    private function extractOrganizerUri(array $vevents): ?string {
        $organizerValues = $this->collectOrganizerValues($vevents);

        if (empty($organizerValues)) {
            return null;
        }

        // Compared untrimmed, as the scheduling plugin and the iTIP broker
        // compare them: a blank ORGANIZER next to a named one, or a value that
        // only differs by surrounding spaces, is a different value.
        if (count(array_unique($organizerValues)) > 1) {
            throw new Forbidden('All VEVENT components must share the same ORGANIZER property.');
        }

        // Only blank ORGANIZERs: nobody is named.
        $organizer = trim(reset($organizerValues));

        return $organizer === '' ? null : $organizer;
    }

    private function collectOrganizerValues(array $vevents): array {
        $organizerValues = [];
        foreach ($vevents as $vevent) {
            // A blank ORGANIZER names nobody: an ATTENDEE needs a real one.
            $organizer = isset($vevent->ORGANIZER) ? trim((string) $vevent->ORGANIZER) : '';
            if (isset($vevent->ATTENDEE) && $organizer === '') {
                throw new Forbidden('A VEVENT with ATTENDEE properties must also have an ORGANIZER.');
            }
            if (isset($vevent->ORGANIZER)) {
                $organizerValues[] = strtolower((string) $vevent->ORGANIZER);
            }
        }
        return $organizerValues;
    }

    private function validateOrganizerAuthorized(string $organizerUri, $calendarPath): void {
        $aclPlugin = $this->server->getPlugin('acl');
        if (!$aclPlugin) {
            return;
        }

        $organizerPrincipal = $aclPlugin->getPrincipalByUri($organizerUri);

        if ($organizerPrincipal === null
            || !$this->isWriteEnabledCalendarSharee($organizerPrincipal, $calendarPath)) {
            throw new Forbidden('The ORGANIZER must be a write-enabled team calendar member.');
        }
    }

    private function isTeamCalendarPath($calendarPath): bool {
        $calendarNode = $this->getCalendarNode($calendarPath);
        $owner = ($calendarNode && method_exists($calendarNode, 'getOwner')) ? $calendarNode->getOwner() : null;

        return Utils::isTeamCalendarFromPrincipal($owner);
    }

    private function isWriteEnabledCalendarSharee(string $organizerPrincipal, $calendarPath): bool {
        $calendarNode = $this->getCalendarNode($calendarPath);
        if (!$calendarNode || !method_exists($calendarNode, 'getInvites')) {
            return false;
        }

        foreach ($calendarNode->getInvites() as $sharee) {
            if ($this->normalizePrincipal($sharee->principal ?? null) === $this->normalizePrincipal($organizerPrincipal)
                && $this->isWriteEnabledAccess((int) ($sharee->access ?? 0))) {
                return true;
            }
        }

        return false;
    }

    private function isWriteEnabledAccess(int $access): bool {
        return in_array($access, [SharingPlugin::ACCESS_READWRITE, SharingPlugin::ACCESS_ADMINISTRATION], true);
    }

    private function getCalendarNode($calendarPath) {
        try {
            return $this->server->tree->getNodeForPath($calendarPath);
        } catch (\Sabre\DAV\Exception\NotFound $e) {
            return null;
        }
    }

    private function normalizePrincipal(?string $principal): ?string {
        return $principal === null ? null : trim($principal, '/');
    }
}
