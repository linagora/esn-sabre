<?php

namespace ESN\CalDAV\Backend\DAO;

use Sabre\DAV\Sharing\Plugin;

class CalendarInstanceDAO extends BaseDAO {
    public function __construct(\MongoDB\Database $db, $collectionName = 'calendarinstances') {
        parent::__construct($db, $collectionName);
    }

    public function findByPrincipalUri($principalUri, array $fields = [], array $sort = []) {
        $query = $this->visibleInstancesQuery($principalUri);
        $options = [];

        if (!empty($fields)) {
            $options['projection'] = array_fill_keys($fields, 1);
        }

        if (!empty($sort)) {
            $options['sort'] = $sort;
        }

        return $this->find($query, $options);
    }

    /**
     * @return \MongoDB\BSON\ObjectId[]
     */
    public function findCalendarIdsByPrincipalUri(string $principalUri): array {
        return $this->getCollection()->distinct('calendarid', $this->visibleInstancesQuery($principalUri));
    }

    private function visibleInstancesQuery($principalUri): array {
        return ['principaluri' => $principalUri, 'hidden' => ['$ne' => true]];
    }

    public function findInstanceByPrincipalUriAndUri($principalUri, $calendarUri, $access = 1) {
        $query = [
            'principaluri' => $principalUri,
            'uri' => $calendarUri,
            'access' => $access
        ];
        $projection = [
            '_id' => 1,
            'calendarid' => 1
        ];
        return $this->findOne($query, ['projection' => $projection]);
    }

    public function createInstance(array $instanceData) {
        $result = $this->insertOne($instanceData);
        return (string) $result->getInsertedId();
    }

    public function updateInstanceById($instanceId, array $newValues) {
        return $this->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($instanceId)],
            ['$set' => $newValues]
        );
    }

    public function updateSharedDisplayNameForPrincipalMatching($calendarId, $principalUri, $oldDisplayName, $newDisplayName) {
        return $this->updateOne(
            [
                'principaluri' => $principalUri,
                'calendarid' => new \MongoDB\BSON\ObjectId($calendarId),
                'access' => ['$gt' => Plugin::ACCESS_SHAREDOWNER],
                'displayname' => $oldDisplayName
            ],
            ['$set' => ['displayname' => $newDisplayName]]
        );
    }

    public function findInstanceById($instanceId, array $projection = []) {
        $options = empty($projection) ? [] : ['projection' => $projection];
        return $this->findOne(['_id' => new \MongoDB\BSON\ObjectId($instanceId)], $options);
    }

    public function deleteInstanceById($instanceId) {
        return $this->deleteOne(['_id' => new \MongoDB\BSON\ObjectId($instanceId)]);
    }

    public function hideInstanceById($instanceId) {
        return $this->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($instanceId)],
            ['$set' => ['hidden' => true]]
        );
    }

    public function unhideInstanceById($instanceId) {
        return $this->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($instanceId)],
            ['$unset' => ['hidden' => '']]
        );
    }

    public function restoreInstanceById($instanceId, array $properties = []) {
        $update = ['$unset' => ['hidden' => '']];
        if (!empty($properties)) {
            $update['$set'] = $properties;
        }
        return $this->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($instanceId)],
            $update
        );
    }

    public function findHiddenDelegationByPrincipalUriAndCalendarId($principalUri, $calendarId) {
        return $this->findOne([
            'principaluri' => $principalUri,
            'calendarid'   => new \MongoDB\BSON\ObjectId($calendarId),
            'hidden'       => true,
            'access'       => ['$gt' => Plugin::ACCESS_SHAREDOWNER],
        ]);
    }

    public function deleteInstancesByCalendarId($calendarId) {
        return $this->deleteMany(['calendarid' => new \MongoDB\BSON\ObjectId($calendarId)]);
    }

    /** @return array[] */
    public function findInstancesByCalendarIdAndShareHref($calendarId, $shareHref) {
        return $this->find(
            ['calendarid' => new \MongoDB\BSON\ObjectId($calendarId), 'share_href' => $shareHref],
            ['projection' => ['uri' => 1]]
        )->toArray();
    }

    public function deleteInstancesByCalendarIdAndShareHref($calendarId, $shareHref) {
        return $this->deleteMany(['calendarid' => new \MongoDB\BSON\ObjectId($calendarId), 'share_href' => $shareHref]);
    }

    public function updateShareeAccess($calendarId, $shareHref, array $updateData) {
        return $this->updateMany(
            ['calendarid' => new \MongoDB\BSON\ObjectId($calendarId), 'share_href' => $shareHref],
            ['$set' => $updateData]
        );
    }

    public function findInvitesByCalendarId($calendarId, array $projection = []) {
        $options = empty($projection) ? [] : ['projection' => $projection];
        return $this->find(['calendarid' => new \MongoDB\BSON\ObjectId($calendarId)], $options);
    }

    // Fetch the source calendar instance for a shared calendar.
    public function findSourceInstanceByCalendarId($calendarId, array $projection = []) {
        $options = empty($projection) ? [] : ['projection' => $projection];
        return $this->findOne(
            [
                'calendarid' => new \MongoDB\BSON\ObjectId($calendarId),
                'access' => Plugin::ACCESS_SHAREDOWNER
            ],
            $options
        );
    }

    public function updatePublicRight($calendarId, $privilege) {
        return $this->updateMany(
            ['calendarid' => new \MongoDB\BSON\ObjectId($calendarId)],
            ['$set' => ['public_right' => $privilege]]
        );
    }

    public function getPublicRight($calendarId) {
        return $this->findOne(
            ['calendarid' => new \MongoDB\BSON\ObjectId($calendarId)],
            ['projection' => ['public_right' => 1]]
        );
    }

    public function updateInviteStatus($instanceId, $status) {
        return $this->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId($instanceId)],
            ['$set' => ['share_invitestatus' => $status]]
        );
    }

    public function findInstancesByPrincipalUriWithAccess($principalUri, array $projection = []) {
        $options = empty($projection) ? [] : ['projection' => $projection];
        return $this->find(['principaluri' => $principalUri], $options);
    }

    public function ensureIndexes() {
        // Create a unique compound index on 'principaluri' and 'uri'
        $this->createIndex(
            ['principaluri' => 1, 'uri' => 1],
            ['unique' => true]
        );
        $this->createIndex(['principaluri' => 1, 'hidden' => 1]);
        $this->createIndex(['principaluri' => 1, 'calendarid' => 1]);
        // Sharees and public right of a calendar: queries filter on 'calendarid', alone or with 'share_href'
        $this->createIndex(['calendarid' => 1, 'share_href' => 1]);
    }
}
