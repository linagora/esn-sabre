<?php

require_once 'vendor/autoload.php';

use \ESN\Utils\AuthTenant as AuthTenant;

define('CONFIG_PATH', 'config.json');

$config = json_decode(file_get_contents(CONFIG_PATH), true);
if (!$config) {
    throw new Exception("Could not load config.json from " . realpath(CONFIG_PATH) . ", Error " . json_last_error());
}
$dbConfig = $config['database'];

// Every setting that used to be read from the process environment now goes
// through ESN\Utils\Env: config.json first, environment second, default last.
\ESN\Utils\Env::init(isset($config['environment']) ? $config['environment'] : null);

define('SABRE_ENV_PRODUCTION', 'production');
define('SABRE_ENV_DEV', 'dev');

define('SABRE_ENV', \ESN\Utils\Env::getString('SABRE_ENV', SABRE_ENV_PRODUCTION));

// settings
date_default_timezone_set('UTC');

\ESN\CalDAV\RecurrenceExpansionLimit::apply();

define('PRINCIPALS_COLLECTION', 'principals');
define('PRINCIPALS_USERS', 'principals/users');
define('PRINCIPALS_TECHNICAL_USER', 'principals/technicalUser');
define('PRINCIPALS_RESOURCES', 'principals/resources');
define('PRINCIPALS_TEAM_CALENDARS', 'principals/team-calendars');
define('PRINCIPALS_TEAM_ADDRESSBOOKS', 'principals/team-addressbooks');
define('PRINCIPALS_DOMAINS', 'principals/domains');
define('JSON_ROOT', 'json');

//Mapping PHP errors to exceptions
function exception_error_handler($errno, $errstr, $errfile, $errline ) {
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
}
set_error_handler("exception_error_handler");

$loggerConfig = isset($config['logger']) ? $config['logger'] : null;

$logger = ESN\Log\EsnLoggerFactory::initLogger($loggerConfig);

$loggerPlugin = new ESN\Log\ExceptionLoggerPlugin($logger);

try {
    $esnMongoConnectionString = $dbConfig['esn']['connectionString'];
    $esnMongoClient = new \MongoDB\Client($esnMongoConnectionString, $dbConfig['esn']['connectionOptions']);
    $sabreMongoConnectionString = $dbConfig['sabre']['connectionString'];
    $sabreMongoClient = new \MongoDB\Client($sabreMongoConnectionString, $dbConfig['sabre']['connectionOptions']);

    $esnMongoDbName = \ESN\Utils\Utils::getDatabaseName("esn", $esnMongoConnectionString, $dbConfig);
    if (!$esnMongoDbName) {
        throw new Exception("Unable to get ESN database name from configuration");
    }
    $sabreMongoDbName =  \ESN\Utils\Utils::getDatabaseName("sabre", $sabreMongoConnectionString, $dbConfig);
    if (!$sabreMongoDbName) {
        throw new Exception("Unable to get SABRE database name from configuration");
    }

    $esnDb = $esnMongoClient->{$esnMongoDbName};
    $sabreDb = $sabreMongoClient->{$sabreMongoDbName};
} catch (Exception $e) {
    // Create a fake server that will abort with the exception right away. This
    // allows us to use SabreDAV's exception handler and output.
    $server = new Sabre\DAV\Server([]);

    // Add stack trace to HTML response in dev mode
    if (SABRE_ENV === SABRE_ENV_DEV) {
        $server->debugExceptions = true;
    }

    $server->addPlugin($loggerPlugin);

    $server->on('beforeMethod:*', function() use ($e) {
        throw new Sabre\DAV\Exception\ServiceUnavailable($e->getTraceAsString());
    }, 1);
    $server->exec();
    return;
}


// Backends
$server = null;
$principalBackend = new ESN\DAVACL\PrincipalBackend\Mongo($esnDb);

if (principalPrivacyEnabled()) {
    $principalBackend = new ESN\DAVACL\PrincipalBackend\PrivatePrincipalBackend($principalBackend, currentPrincipalProvider($server));
}

$addressbookBackend = new ESN\CardDAV\Backend\Esn($sabreDb, $principalBackend);
$schedulingObjectTTLInDays = $dbConfig['schedulingObjectTTLInDays'] ?? 56;
$calendarBackend = new ESN\CalDAV\Backend\Esn($sabreDb, $principalBackend, $schedulingObjectTTLInDays);
$calendarRoot = new ESN\CalDAV\CalendarRoot($principalBackend, $calendarBackend, $esnDb);

// Directory structure
$tree = [
    new Sabre\DAV\SimpleCollection(PRINCIPALS_COLLECTION, [
      new ESN\CalDAV\Principal\Collection($principalBackend, PRINCIPALS_USERS),
      new ESN\CalDAV\Principal\ResourceCollection($principalBackend, PRINCIPALS_RESOURCES),
      new ESN\CalDAV\Principal\TeamCalendarCollection($principalBackend, PRINCIPALS_TEAM_CALENDARS),
      new Sabre\DAVACL\PrincipalCollection($principalBackend, PRINCIPALS_TEAM_ADDRESSBOOKS),
      new Sabre\CalDAV\Principal\Collection($principalBackend, PRINCIPALS_TECHNICAL_USER),
      new Sabre\CalDAV\Principal\Collection($principalBackend, PRINCIPALS_DOMAINS)
    ]),
    $calendarRoot,
    new ESN\CardDAV\AddressBookRoot($principalBackend, $addressbookBackend),
];

// ESN\DAV\Tree caches the nodes nodeExists() resolves: Sabre's own re-reads them on every call.
$server = new ESN\DAV\Server(new ESN\DAV\Tree(new Sabre\DAV\SimpleCollection('root', $tree)));

// logger plugin
$server->addPlugin($loggerPlugin);

// Parse cache, shared with the CalDAV backend: a write is handled by a handful of
// plugins that each need the old or the new calendar object, and parsing VObject
// data is the most expensive part of the request. Registered early so every other
// plugin can reach it through ESN\DAV\VObjectCachePlugin::cacheFor().
$server->addPlugin(new ESN\DAV\VObjectCachePlugin($calendarBackend->getVObjectCache()));

// Responses hold per-principal data: forbid browsers from reusing them across credentials.
$server->addPlugin(new ESN\DAV\PrivateCachePlugin());

// jCard / jCal bodies get their own ETag: a conditional GET must not answer one format with the other.
$server->addPlugin(new ESN\DAV\JsonRepresentationETagPlugin());

// Refuse "." and ".." as resource names: clients resolve them to the parent collection.
$server->addPlugin(new ESN\DAV\DotSegmentNameGuardPlugin());

// Auth backend
$authBackend = new ESN\DAV\Auth\Backend\Esn($config['esn']['apiRoot'], $config['webserver']['realm'], $principalBackend, $server, SABRE_ENV === SABRE_ENV_DEV);
$server->on('auth:success',
            function(AuthTenant $authTenant) use ($principalBackend, $calendarRoot) {
                $principalBackend->setAuthTenant($authTenant);
                $calendarRoot->setAuthTenant($authTenant);
            }, 1);

// Default address books and calendar, checked once per principal rather than on every request.
$server->addPlugin(new ESN\DAV\Provisioning\DefaultCollectionsPlugin(
    $addressbookBackend,
    $calendarBackend,
    new ESN\DAV\Provisioning\ApcuProvisionedPrincipals()
));

// Add stack trace to HTML response in dev mode
if (SABRE_ENV === SABRE_ENV_DEV) {
    $server->debugExceptions = true;
}


$server->setBaseUri($config['webserver']['baseUri']);

// Server Plugins
$authPlugin = new Sabre\DAV\Auth\Plugin($authBackend);
$authPlugin->autoRequireLogin = true;
$server->addPlugin($authPlugin);

$aclPlugin = new ESN\DAVACL\HomeListingAclPlugin();
$aclPlugin->allowUnauthenticatedAccess = false;
$aclPlugin->principalCollectionSet = [
    PRINCIPALS_USERS,
    PRINCIPALS_RESOURCES,
    PRINCIPALS_TEAM_CALENDARS,
    PRINCIPALS_DOMAINS
];
$aclPlugin->adminPrincipals[] = PRINCIPALS_TECHNICAL_USER;
$server->addPlugin($aclPlugin);
$authPlugin->autoRequireLogin = true;

// JSON api support for DAVACL plugin
$esnAclPlugin = new ESN\DAVACL\Plugin();
$server->addPlugin($esnAclPlugin);

// Clean up the sync change logs, see doc/JSON-API.md § "POST /changelogs?action=prune"
$server->addPlugin(new ESN\DAV\ChangeLog\ChangeLogPlugin(
    $sabreDb,
    new ESN\DAV\ChangeLog\ChangeLogPruner($sabreDb, $logger),
    ESN\DAV\ChangeLog\ChangeLogRetention::fromConfig($dbConfig)
));

// JSON api support
$jsonPlugin = new ESN\JSON\Plugin(JSON_ROOT);
$server->addPlugin($jsonPlugin);

// TEXT api support (iphone)
$textPlugin = new ESN\CalDAV\TextPlugin("text");
$server->addPlugin($textPlugin);

// FREEBUSY api support
$freeBusyPlugin = new ESN\JSON\FreeBusyPlugin();
$server->addPlugin($freeBusyPlugin);

// CalDAV support
$caldavPlugin = new ESN\CalDAV\Plugin();
$server->addPlugin($caldavPlugin);

// RFC 7986 CONFERENCE property derived from X-OPENPAAS-VIDEOCONFERENCE
$server->addPlugin(new ESN\CalDAV\VideoConferencePlugin(
    \ESN\Utils\Env::getString('TRUSTED_VIDEO_URL_BASE')
));

// Private event sanitization for delegated calendars
$privateEventPlugin = new ESN\CalDAV\PrivateEventPlugin();
$server->addPlugin($privateEventPlugin);

// Inline binary attachment policy (ATTACH;VALUE=BINARY)
// CALDAV_BINARY_ATTACHMENT_MODE = allow | reject | filter | offload (default: filter)
$attachmentMode = \ESN\Utils\Env::getString('CALDAV_BINARY_ATTACHMENT_MODE', ESN\CalDAV\BinaryAttachmentPlugin::MODE_FILTER);
$binaryAttachmentPlugin = new ESN\CalDAV\BinaryAttachmentPlugin(
    $attachmentMode,
    \ESN\Utils\Env::getString('TRUSTED_ATTACH_URL_BASE'),
    strtolower($attachmentMode) === ESN\CalDAV\BinaryAttachmentPlugin::MODE_OFFLOAD
        ? new ESN\CalDAV\AttachmentUploadClient(
            rtrim($config['esn']['apiRoot'], '/') . '/api/attachments') : null
);
$server->addPlugin($binaryAttachmentPlugin);

// Validate team-calendar ORGANIZER on PUT.
$server->addPlugin(new ESN\CalDAV\OrganizerValidationPlugin());

// CardDAV support
$carddavPlugin = new ESN\CardDAV\CardDAVPlugin();
$server->addPlugin($carddavPlugin);

$carddavJsonPlugin = new ESN\CardDAV\Plugin();
$server->addPlugin($carddavJsonPlugin);

// Inline photo policy (PHOTO;ENCODING=b, PHOTO;VALUE=BINARY, data: URI)
// CARDDAV_INLINE_ATTACHMENT_MODE = allow | reject | filter (default: filter)
$server->addPlugin(new ESN\CardDAV\InlinePhotoPlugin(
    \ESN\Utils\Env::getString('CARDDAV_INLINE_ATTACHMENT_MODE', ESN\CardDAV\InlinePhotoPlugin::MODE_FILTER),
    \ESN\Utils\Env::getString('TRUSTED_ATTACH_URL_BASE')
));

// Runs the card write guards above on COPY and MOVE into an address book
$server->addPlugin(new ESN\CardDAV\CopyMoveGuardPlugin());

// vCard export plugin
$vcfPlugin = new Sabre\CardDAV\VCFExportPlugin();
$server->addPlugin($vcfPlugin);

// CardDAV subscription support
$carddavSubscriptionPlugin = new ESN\CardDAV\Subscriptions\Plugin();
$server->addPlugin($carddavSubscriptionPlugin);

// CardDAV sharing support
$carddavSharingPlugin = new ESN\CardDAV\Sharing\Plugin();
$server->addPlugin($carddavSharingPlugin);

$carddavSharingListenerPlugin = new ESN\CardDAV\Sharing\ListenerPlugin($addressbookBackend);
$server->addPlugin($carddavSharingListenerPlugin);

// Calendar subscription support
$server->addPlugin(
    new ESN\CalDAV\Subscriptions\Plugin()
);

// Calendar sharing support
$server->addPlugin(new ESN\DAV\Sharing\Plugin($esnDb));
$server->addPlugin(new Sabre\CalDAV\SharingPlugin());

// WebDAV-Sync plugin
$server->addPlugin(new Sabre\DAV\Sync\Plugin());

// Support for html frontend (only available in dev mode)
if (SABRE_ENV === SABRE_ENV_DEV) {
    $browser = new Sabre\DAV\Browser\Plugin();
    $server->addPlugin($browser);
}

// Calendar Ics Export support
$icsExportPlugin = new ESN\CalDAV\ICSExportPlugin();
$server->addPlugin($icsExportPlugin);

// Rabbit publisher plugins - use lazy AMQP connection (only opens when publish() is called)
if (!empty($config['amqp']['host'])) {
    // Pass config to AMQPPublisher - connection opens lazily on first publish()
    $AMQPPublisher = new ESN\Publisher\AMQPPublisher($config['amqp']);
    $eventRealTimePlugin = new ESN\Publisher\CalDAV\EventRealTimePlugin($AMQPPublisher, $calendarBackend);
    $server->addPlugin($eventRealTimePlugin);

    $calendarRealTimePlugin = new ESN\Publisher\CalDAV\CalendarRealTimePlugin($AMQPPublisher, $calendarBackend);
    $server->addPlugin($calendarRealTimePlugin);

    $subscriptionRealTimePlugin = new ESN\Publisher\CalDAV\SubscriptionRealTimePlugin($AMQPPublisher, $calendarBackend->getEventEmitter());
    $server->addPlugin($subscriptionRealTimePlugin);

    $contactRealTimePlugin = new ESN\Publisher\CardDAV\ContactRealTimePlugin($AMQPPublisher);
    $server->addPlugin($contactRealTimePlugin);

    $addressBookRealTimePlugin = new ESN\Publisher\CardDAV\AddressBookRealTimePlugin($AMQPPublisher, $addressbookBackend);
    $server->addPlugin($addressBookRealTimePlugin);

    $subscriptionRealTimePlugin = new ESN\Publisher\CardDAV\SubscriptionRealTimePlugin($AMQPPublisher, $addressbookBackend);
    $server->addPlugin($subscriptionRealTimePlugin);

    $server->addPlugin(new ESN\CalDAV\TeamCalendarSchedulingRecipientPlugin($calendarBackend));
    $server->addPlugin(new ESN\CalDAV\Schedule\AMQPSchedulePlugin($AMQPPublisher, $principalBackend));
}

$server->addPlugin(new ESN\CalDAV\Schedule\ITipPlugin($principalBackend));

$server->addPlugin(new ESN\CalDAV\ParticipationPlugin());

$server->addPlugin(new ESN\CalDAV\MobileRequestPlugin());

$server->addPlugin(new ESN\CardDAV\MobileRequestPlugin());

$server->addPlugin(new ESN\CalDAV\ImportPlugin());

$server->addPlugin(new ESN\DAV\XHttpMethodOverridePlugin());

// Refuses DTDs (libxml2 CVE-2026-6653) right after authentication, before any XML parsing.
$server->addPlugin(new ESN\DAV\XmlDoctypeGuardPlugin());

$server->addPlugin(new ESN\DAV\ReportBodyValidationPlugin());

$server->addPlugin(new ESN\DAV\XmlBodyDeserializationPlugin());

// Logger request plugin
if (SABRE_ENV === SABRE_ENV_DEV) {
    $requestLoggerPlugin = new  ESN\Log\RequestLoggerPlugin();
    $server->addPlugin($requestLoggerPlugin);
}

// And off we go!
$server->exec();

function principalPrivacyEnabled() {
    // Missing, empty or invalid setting keeps privacy enabled; only an
    // explicit false disables it.
    return \ESN\Utils\Env::getBoolean('PRINCIPAL_PRIVACY', true);
}

function currentPrincipalProvider(&$server) {
    return function() use (&$server) {
        $authPlugin = $server ? $server->getPlugin('auth') : null;
        return $authPlugin ? $authPlugin->getCurrentPrincipal() : null;
    };
}
