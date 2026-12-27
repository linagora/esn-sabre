<?php

namespace ESN\CalDAV\Backend\Service;

use ESN\CalDAV\Backend\DAO\CalendarInstanceDAO;
use ESN\DAV\Sharing\ShareeList;
use ESN\Utils\Utils;
use Sabre\Event\EventEmitter;

/**
 * Calendar Sharing Service
 *
 * Handles all calendar sharing operations including:
 * - Managing sharees (invites)
 * - Public rights management
 * - Invite status updates
 */
class CalendarSharingService {
    const GRANTABLE_ACCESSES = [
        \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS,
        \Sabre\DAV\Sharing\Plugin::ACCESS_READ,
        \Sabre\DAV\Sharing\Plugin::ACCESS_READWRITE,
        \ESN\DAV\Sharing\Plugin::ACCESS_ADMINISTRATION,
        \ESN\DAV\Sharing\Plugin::ACCESS_FREEBUSY,
    ];
    const INVITES_PROJECTION = [
        'principaluri' => 1,
        'access' => 1,
        'share_href' => 1,
        'share_invitestatus' => 1,
        'share_displayname' => 1
    ];

    private $calendarInstanceDAO;
    private $eventEmitter;

    public function __construct(CalendarInstanceDAO $calendarInstanceDAO, EventEmitter $eventEmitter) {
        $this->calendarInstanceDAO = $calendarInstanceDAO;
        $this->eventEmitter = $eventEmitter;
    }

    /**
     * Transform MongoDB row to Sharee object
     *
     * @param array $row MongoDB document
     * @return \Sabre\DAV\Xml\Element\Sharee|null Sharee object or null if invalid
     */
    private function asSharee($row) {
        // Skip invalid invites
        if ($row['share_invitestatus'] === \Sabre\DAV\Sharing\Plugin::INVITE_INVALID) {
            return null;
        }

        return new \Sabre\DAV\Xml\Element\Sharee([
            'href' => isset($row['share_href'])
                ? $row['share_href']
                : \Sabre\HTTP\encodePath($row['principaluri']),
            'access' => (int) $row['access'],
            'inviteStatus' => (int) $row['share_invitestatus'],
            'properties' => !empty($row['share_displayname'])
                ? [ '{DAV:}displayname' => $row['share_displayname'] ]
                : [],
            'principal' => $row['principaluri']
        ]);
    }

    /**
     * Update calendar invites/sharees
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param array $sharees Array of Sharee objects
     * @return array Calendar instances affected by changes
     */
    public function updateInvites($calendarId, array $sharees) {
        list($calendarId, $instanceId) = $calendarId;

        // Validate every level before writing anything, so a bad sharee does not leave a partial update.
        foreach($sharees as $sharee) {
            $this->assertGrantableAccess($sharee);
        }

        $currentInvites = $this->getInvites([$calendarId, $instanceId]);
        $existingInstance = $this->calendarInstanceDAO->findInstanceById($instanceId, ['_id' => 0]);
        foreach($sharees as $sharee) {
            if ($sharee->access !== \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS && $this->isSelfDelegation($sharee, $existingInstance, $currentInvites)) {
                throw new \Sabre\DAV\Exception\BadRequest('Cannot delegate a calendar to yourself');
            }
        }

        $sourceCalendarPath = $this->getSourceCalendarPath($calendarId);

        $calendarInstances = [];

        foreach(ShareeList::resolve($sharees, $currentInvites) as $sharee) {
            foreach ($this->processSharee($calendarId, $sharee, $currentInvites, $existingInstance) as $result) {
                if ($sourceCalendarPath) {
                    $result['sourceCalendarPath'] = $sourceCalendarPath;
                }
                $calendarInstances[] = $result;
            }
        }

        $this->eventEmitter->emit('esn:updateSharees', [$calendarInstances]);

        return $calendarInstances;
    }

    /**
     * Sabre's share-access parser also yields the owner levels (shared-owner,
     * not-shared). A sharee instance stored with one of them would act as a
     * second owner instance: full owner ACL, and its deletion would destroy
     * the whole calendar.
     */
    private function assertGrantableAccess($sharee) {
        if (!in_array($sharee->access, self::GRANTABLE_ACCESSES, true)) {
            throw new \Sabre\DAV\Exception\BadRequest('Unsupported share-access for a calendar sharee');
        }
    }

    // Always resolve the owner instance: a delegated admin may update sharees through their own copy.
    private function getSourceCalendarPath($calendarId) {
        $instance = $this->calendarInstanceDAO->findSourceInstanceByCalendarId($calendarId, ['principaluri' => 1, 'uri' => 1]);

        if (empty($instance['principaluri']) || empty($instance['uri'])) {
            return null;
        }

        return Utils::calendarPathFromUri($instance['principaluri'], $instance['uri']);
    }

    /**
     * Process a single sharee (create, update, or delete)
     *
     * @param string $calendarId
     * @param object $sharee
     * @param array $currentInvites
     * @param array $existingInstance
     * @return array[] the data of each calendar instance changed
     */
    private function processSharee($calendarId, $sharee, $currentInvites, $existingInstance) {
        if ($sharee->access === \Sabre\DAV\Sharing\Plugin::ACCESS_NOACCESS) {
            return $this->removeSharee($calendarId, $sharee);
        }

        $this->setShareeInviteStatus($sharee);

        // Check if sharee already exists (update case)
        $oldSharee = ShareeList::invite($sharee->href, $currentInvites);
        if ($oldSharee) {
            return $this->updateSharee($calendarId, $sharee, $oldSharee);
        }

        // New sharee (create case)
        return [$this->createSharee($calendarId, $sharee, $existingInstance)];
    }

    private function isSelfDelegation($sharee, $existingInstance, $currentInvites) {
        if (is_null($sharee->principal)) {
            return false;
        }

        if (!empty($existingInstance['principaluri']) && $sharee->principal === $existingInstance['principaluri']) {
            return !$this->isKeepingOwnExistingDelegation($sharee, $currentInvites);
        }

        foreach($currentInvites as $currentInvite) {
            if ((int) $currentInvite->access === \Sabre\DAV\Sharing\Plugin::ACCESS_SHAREDOWNER &&
                $sharee->principal === $currentInvite->principal) {
                return true;
            }
        }

        return false;
    }

    private function isKeepingOwnExistingDelegation($sharee, $currentInvites) {
        foreach($currentInvites as $currentInvite) {
            if ($currentInvite->principal === $sharee->principal &&
                $currentInvite->href === $sharee->href &&
                (int) $currentInvite->access === (int) $sharee->access) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove a sharee from calendar
     *
     * @param string $calendarId
     * @param object $sharee
     * @return array[] the data of each calendar instance removed
     */
    private function removeSharee($calendarId, $sharee) {
        $instances = $this->calendarInstanceDAO->findInstancesByCalendarIdAndShareHref($calendarId, $sharee->href);
        $this->calendarInstanceDAO->deleteInstancesByCalendarIdAndShareHref($calendarId, $sharee->href);

        return $this->changesOf($instances, 'delete', $sharee);
    }

    /**
     * A calendar shared before the hrefs of a request were made distinct may have several
     * instances with the same one.
     */
    private function changesOf(iterable $instances, string $type, $sharee): array {
        $changes = [];
        foreach ($instances as $instance) {
            $changes[] = [
                'uri' => $instance['uri'],
                'type' => $type,
                'sharee' => $sharee
            ];
        }

        return $changes;
    }

    /**
     * Update existing sharee access and properties
     *
     * @param string $calendarId
     * @param object $sharee
     * @param object $oldSharee
     * @return array[] the data of each calendar instance updated
     */
    private function updateSharee($calendarId, $sharee, $oldSharee) {
        $sharee->properties = array_merge($oldSharee->properties, $sharee->properties);

        $updateData = [
            'access' => $sharee->access,
            'share_displayname' => isset($sharee->properties['{DAV:}displayname'])
                ? $sharee->properties['{DAV:}displayname']
                : null,
            'share_invitestatus' => $sharee->inviteStatus ?: $oldSharee->inviteStatus
        ];

        $this->calendarInstanceDAO->updateShareeAccess($calendarId, $sharee->href, $updateData);

        return $this->changesOf(
            $this->calendarInstanceDAO->findInstancesByCalendarIdAndShareHref($calendarId, $sharee->href), 'update', $sharee
        );
    }

    /**
     * Create new sharee instance
     *
     * @param string $calendarId
     * @param object $sharee
     * @param array $existingInstance Base instance to clone from
     * @return array Calendar instance data
     */
    private function createSharee($calendarId, $sharee, $existingInstance) {
        $newInstance = $existingInstance;
        unset($newInstance['_id']); // Ensure MongoDB generates a new _id

        $newInstance['calendarid'] = new \MongoDB\BSON\ObjectId($calendarId);
        $newInstance['principaluri'] = $sharee->principal;
        $newInstance['access'] = $sharee->access;
        $newInstance['uri'] = \Sabre\DAV\UUIDUtil::getUUID();
        $newInstance['share_href'] = $sharee->href;
        $newInstance['share_displayname'] = isset($sharee->properties['{DAV:}displayname'])
            ? $sharee->properties['{DAV:}displayname']
            : null;
        $newInstance['share_invitestatus'] = $sharee->inviteStatus ?: \Sabre\DAV\Sharing\Plugin::INVITE_NORESPONSE;

        $this->calendarInstanceDAO->createInstance($newInstance);

        return [
            'uri' => $newInstance['uri'],
            'type' => 'create',
            'sharee' => $sharee
        ];
    }

    /**
     * Set invite status for sharee based on principal validity
     *
     * @param object $sharee
     */
    private function setShareeInviteStatus($sharee) {
        if (is_null($sharee->principal)) {
            $sharee->inviteStatus = \Sabre\DAV\Sharing\Plugin::INVITE_INVALID;
        } else {
            $sharee->inviteStatus = \Sabre\DAV\Sharing\Plugin::INVITE_ACCEPTED;
        }
    }

    /**
     * Get all invites for a calendar
     *
     * @param array $calendarId [calendarId, instanceId]
     * @return array Array of Sharee objects
     */
    public function getInvites($calendarId) {
        $calendarId = $calendarId[0];

        $res = $this->calendarInstanceDAO->findInvitesByCalendarId($calendarId, self::INVITES_PROJECTION);

        $result = [];
        foreach ($res as $row) {
            $sharee = $this->asSharee($row);
            if ($sharee !== null) {
                $result[] = $sharee;
            }
        }

        return $result;
    }

    /**
     * Save calendar public right privilege
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param string $privilege Privilege level
     * @param array $calendarInfo Calendar metadata
     * @param callable $deleteSubscribersCallback Callback to delete subscribers
     * @param callable $getCalendarPathCallback Callback to get calendar path
     */
    public function saveCalendarPublicRight($calendarId, $privilege, $calendarInfo, $deleteSubscribersCallback, $getCalendarPathCallback) {
        $calendarId = $this->prepareRequestForCalendarPublicRight($calendarId);

        $this->calendarInstanceDAO->updatePublicRight($calendarId, $privilege);

        $calendarPath = $getCalendarPathCallback($calendarInfo['principaluri'], $calendarInfo['uri']);

        if (!in_array($privilege, ['{DAV:}read', '{DAV:}write'])) {
            $this->eventEmitter->emit('esn:updatePublicRight', [$calendarPath, false]);
            $ownerInstance = $this->ownerInstanceOf($calendarId, $calendarInfo);
            $deleteSubscribersCallback($ownerInstance['principaluri'], $ownerInstance['uri']);
        } else {
            $this->eventEmitter->emit('esn:updatePublicRight', [$calendarPath]);
        }
    }

    /**
     * The subscriptions point to the owner's instance of a calendar: a delegate unpublishes it through their own.
     *
     * @param string $calendarId
     * @param array $calendarInfo the instance the request came through, used when the owner's one is not found
     * @return array principaluri and uri of the owner's instance
     */
    private function ownerInstanceOf($calendarId, array $calendarInfo) {
        $instance = $this->calendarInstanceDAO->findSourceInstanceByCalendarId($calendarId, ['principaluri' => 1, 'uri' => 1]);

        return empty($instance['principaluri']) || empty($instance['uri']) ? $calendarInfo : $instance;
    }

    /**
     * Get calendar public right privilege
     *
     * @param array $calendarId [calendarId, instanceId]
     * @return string|null Public right privilege or null
     */
    public function getCalendarPublicRight($calendarId) {
        $calendarId = $this->prepareRequestForCalendarPublicRight($calendarId);

        $mongoRes = $this->calendarInstanceDAO->getPublicRight($calendarId);

        return isset($mongoRes['public_right']) ? $mongoRes['public_right'] : null;
    }

    /**
     * Save calendar invite status
     *
     * @param array $calendarId [calendarId, instanceId]
     * @param int $status Invite status
     */
    public function saveCalendarInviteStatus($calendarId, $status) {
        $instanceId = $calendarId[1];

        $this->calendarInstanceDAO->updateInviteStatus($instanceId, $status);
    }

    /**
     * Prepare calendar ID for public right operations (extract calendarId from array)
     *
     * @param array $calendarId [calendarId, instanceId]
     * @return string Calendar ID
     */
    public function prepareRequestForCalendarPublicRight($calendarId) {
        return $calendarId[0];
    }

    /**
     * Restore a hidden delegation for a user on a given calendar.
     * Returns true if a hidden delegation was found and restored, false otherwise.
     *
     * @param string $principalUri       principal URI of delegated user
     * @param string $ownerPrincipalUri  principal URI of owner of the source calendar
     * @param string $calendarUri        calendarId in 'calendars/baseId/calendarId'
     * @param array  $properties         optional fields to update on restore (e.g. displayname, calendarcolor)
     * @return bool
     */
    public function restoreHiddenDelegation($principalUri, $ownerPrincipalUri, $calendarUri, array $properties = []) {
        $ownerInstance = $this->calendarInstanceDAO->findInstanceByPrincipalUriAndUri(
            $ownerPrincipalUri,
            $calendarUri
        );

        if (!$ownerInstance) {
            return false;
        }

        $row = $this->calendarInstanceDAO->findHiddenDelegationByPrincipalUriAndCalendarId(
            $principalUri,
            (string) $ownerInstance['calendarid']
        );

        if (!$row) {
            return false;
        }

        $this->calendarInstanceDAO->restoreInstanceById((string) $row['_id'], $properties);

        return true;
    }
}
