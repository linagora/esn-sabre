<?php

namespace ESN\CalDAV\Schedule;

use ESN\Publisher\Publisher;
use ESN\Utils\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\VObject\Reader;

require_once ESN_TEST_BASE . '/DAV/ServerMock.php';

/**
 * The platform mails the ATTENDEEs of the EMAIL alarms stored in a calendar from its own address:
 * an invitation must not choose them.
 *
 * @medium
 */
class ReceivedEmailAlarmsTest extends \ESN\DAV\ServerMock {

    const ME = 'robertocarlos@realmadrid.com';
    const COLLEAGUE = 'johndoe@example.org';
    const OUTSIDER = 'mallory@evil.test';
    const VICTIM = 'victim@elsewhere.test';
    const UID = 'received-alarms';

    private $scheduleStatus;

    function setUp(): void {
        Env::reset();
        parent::setUp();

        $publisher = new class implements Publisher {
            function publish($topic, $message) {
            }
        };
        $this->server->addPlugin(new AMQPSchedulePlugin($publisher, $this->principalBackend));
        $this->server->addPlugin(new ITipPlugin($this->principalBackend));
        $this->server->on('iTip', function ($message) {
            $this->scheduleStatus = $message->scheduleStatus;
        }, 200);
    }

    protected function tearDown(): void {
        Env::reset();
        parent::tearDown();
    }

    function testRequestOfAPlatformUserOnlyKeepsTheRecipientInItsEmailAlarms() {
        $this->deliver(self::COLLEAGUE, [
            $this->emailAlarm('shared', [self::ME, self::VICTIM]),
            $this->emailAlarm('others', [self::VICTIM, self::COLLEAGUE])
        ]);

        $this->assertSame([['mailto:' . self::ME]], $this->storedEmailAlarmAttendees());
        $this->assertStringNotContainsString(self::VICTIM, $this->stored());
    }

    function testRequestOfAnOutsiderHasNoEmailAlarmLeft() {
        $this->deliver(self::OUTSIDER, [
            $this->emailAlarm('shared', [self::ME, self::VICTIM]),
            $this->emailAlarm('mine', [self::ME]),
            "BEGIN:VALARM\r\nUID:popup\r\nACTION:DISPLAY\r\nDESCRIPTION:Reminder\r\nTRIGGER:-PT5M\r\nEND:VALARM\r\n"
        ]);

        $alarms = Reader::read($this->stored())->VEVENT->select('VALARM');
        $this->assertSame(['DISPLAY'], array_map(fn($alarm) => (string) $alarm->ACTION, array_values($alarms)));
    }

    function testTheItipVerbIsFilteredToo() {
        $this->deliver(self::OUTSIDER, [$this->emailAlarm('shared', [self::ME, self::VICTIM])], 1, 'ITIP');

        $this->assertSame([], $this->storedEmailAlarmAttendees());
    }

    function testAlarmsAreFilteredWithoutRecipientScheduling() {
        Env::init(['SABRE_EMAIL_VALARM_RECIPIENT_SCHEDULING' => 'false']);

        $this->deliver(self::COLLEAGUE, [$this->emailAlarm('shared', [self::ME, self::VICTIM])]);

        $this->assertSame([['mailto:' . self::ME]], $this->storedEmailAlarmAttendees());
    }

    function testAPlatformUserOfAnotherDomainIsNotAnOutsider() {
        $domainId = new \MongoDB\BSON\ObjectId();
        $this->esndb->domains->insertOne(['_id' => $domainId, 'name' => 'other-domain.test']);
        $this->esndb->users->insertOne([
            'accounts' => [['type' => 'email', 'emails' => ['zoe@other-domain.test']]],
            'domains' => [['domain_id' => $domainId]]
        ]);

        $this->deliver('zoe@other-domain.test', [$this->emailAlarm('shared', [self::ME, self::VICTIM])]);

        $this->assertSame([['mailto:' . self::ME]], $this->storedEmailAlarmAttendees());
    }

    function testOverridesAreFiltered() {
        $this->deliver(self::COLLEAGUE, [$this->emailAlarm('shared', [self::ME, self::VICTIM])], 1, 'POST', true);

        $this->assertSame([['mailto:' . self::ME], ['mailto:' . self::ME]], $this->storedEmailAlarmAttendees());
    }

    function testAnAlarmForAnAliasOfTheRecipientIsKept() {
        $this->esndb->users->updateOne(
            ['_id' => new \MongoDB\BSON\ObjectId('54b64eadf6d7d8e41d263e0f')],
            ['$push' => ['accounts.0.emails' => 'bob3@example.org']]
        );

        $this->deliver(self::COLLEAGUE, [$this->emailAlarm('shared', ['bob3@example.org', self::VICTIM])]);

        $this->assertSame([['mailto:bob3@example.org']], $this->storedEmailAlarmAttendees());
    }

    public static function disguisedEmailAlarms(): array {
        return [
            'lower case' => ['ACTION:EMAIL', 'ACTION:email'],
            'behind another ACTION' => ['ACTION:EMAIL', "ACTION:DISPLAY\r\nACTION:EMAIL"],
            'behind a grouped ACTION' => ['ACTION:EMAIL', "a.ACTION:DISPLAY\r\nACTION:EMAIL"],
            'ACTION with a control character' => ['ACTION:EMAIL', "ACTION:EM\x01AIL"],
            'ACTION with an invalid name' => ['ACTION:EMAIL', "ACTION:DISPLAY\r\n..ACTION:EMAIL", 'ACTION:EMAIL'],
            'ATTENDEE with an invalid name' => ['ATTENDEE:', 'ATTENDEE:mailto:' . self::ME . "\r\n..ATTENDEE:"],
            'recipient that is not a calendar address' => ['ATTENDEE:', 'ATTENDEE;VALUE=TEXT:'],
        ];
    }

    #[DataProvider('disguisedEmailAlarms')]
    function testDisguisedEmailAlarmsAreFiltered(string $search, string $replacement, string $unexpected = self::VICTIM) {
        $this->deliver(self::COLLEAGUE, [str_replace($search, $replacement, $this->emailAlarm('others', [self::VICTIM]))]);

        $this->assertStringNotContainsString($unexpected, $this->stored());
    }

    public static function receivedUids(): array {
        return [
            'forged personal UID' => ['alarm-personal-1111'],
            'UID of another client' => ['1111'],
            'blank UID' => [' '],
            'organizer UID' => ['alarm-organizer-1111'],
        ];
    }

    #[DataProvider('receivedUids')]
    function testAReceivedAlarmIsReplacedThenRemovedByLaterUpdates(string $uid) {
        $this->deliver(self::COLLEAGUE, [$this->emailAlarm($uid, [self::ME])]);
        $this->assertOnlyOrganizerAlarm('-PT10M');

        $this->deliver(self::COLLEAGUE, [$this->emailAlarm($uid, [self::ME], '-PT20M')], 2);
        $this->assertOnlyOrganizerAlarm('-PT20M');

        $this->deliver(self::COLLEAGUE, [], 3);
        $this->assertSame([], $this->storedEmailAlarms());
    }

    function testAnUpdateReplacesTheAlarmStoredUnderTheUidOfTheOrganizer() {
        $this->store([$this->emailAlarm('1111', [self::ME])]);

        $this->deliver(self::COLLEAGUE, [$this->emailAlarm('1111', [self::ME], '-PT20M')], 2);

        $this->assertOnlyOrganizerAlarm('-PT20M');
    }

    public static function filteredAlarms(): array {
        return [
            'of an outsider' => [self::OUTSIDER, [self::ME, self::VICTIM]],
            'no longer naming the recipient' => [self::COLLEAGUE, [self::VICTIM]],
        ];
    }

    #[DataProvider('filteredAlarms')]
    function testAnUpdateRemovesTheAlarmStoredBeforeTheFilter(string $organizer, array $recipients) {
        $this->store([$this->emailAlarm('1111', [self::ME, self::VICTIM])], $organizer);

        $this->deliver($organizer, [$this->emailAlarm('1111', $recipients, '-PT20M')], 2);

        $this->assertStringContainsString('SUMMARY:Invitation 2', $this->stored());
        $this->assertSame([], $this->storedEmailAlarms());
    }

    function testAReceivedUidDoesNotReplaceAPersonalAlarm() {
        $this->store([$this->emailAlarm('alarm-personal-1111', [self::ME])]);

        $this->deliver(self::COLLEAGUE, [$this->emailAlarm('alarm-personal-1111', [self::ME], '-PT20M')], 2);

        $triggers = array_map(fn($alarm) => $alarm->TRIGGER->getValue(), $this->storedEmailAlarms());
        $this->assertEqualsCanonicalizing(['-PT10M', '-PT20M'], $triggers);
        $this->assertStringContainsString('UID:alarm-personal-1111', $this->stored());
    }

    private function assertOnlyOrganizerAlarm(string $trigger): void {
        $alarms = $this->storedEmailAlarms();
        $this->assertCount(1, $alarms);
        $this->assertStringStartsWith('alarm-organizer-', (string) $alarms[0]->UID);
        $this->assertSame($trigger, $alarms[0]->TRIGGER->getValue());
    }

    private function store(array $alarms, string $organizer = self::COLLEAGUE): void {
        $this->caldavBackend->createCalendarObject($this->cal['id'], self::UID . '.ics', $this->event($organizer, $alarms));
    }

    private function deliver(string $organizer, array $alarms, int $sequence = 1, string $verb = 'POST', bool $recurring = false): void {
        $this->scheduleStatus = null;
        $request = \Sabre\HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => $verb,
            'HTTP_CONTENT_TYPE' => 'application/json',
            'REQUEST_URI' => $verb === 'POST' ? '/itip' : '/calendars/54b64eadf6d7d8e41d263e0f'
        ]);
        $request->setBody(json_encode([
            'method' => 'REQUEST', 'uid' => self::UID, 'sequence' => $sequence,
            'sender' => $organizer, 'recipient' => self::ME, 'ical' => $this->event($organizer, $alarms, $sequence, $recurring)
        ]));
        $this->server->tree->markDirty('calendars');
        $response = $this->request($request);

        $this->assertSame(204, $response->getStatus(), $response->getBodyAsString());
        $this->assertSame('1.2;Message delivered locally', $this->scheduleStatus);
    }

    private function event(string $organizer, array $alarms, int $sequence = 1, bool $recurring = false): string {
        $vevent = fn(string $dates) => "BEGIN:VEVENT\r\nUID:" . self::UID . "\r\nDTSTAMP:2035010{$sequence}T000000Z\r\n$dates\r\nDURATION:PT1H\r\n"
            . "SUMMARY:Invitation $sequence\r\nSEQUENCE:$sequence\r\nORGANIZER:mailto:$organizer\r\nATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:" . self::ME . "\r\n"
            . implode('', $alarms) . "END:VEVENT\r\n";
        $vevents = $recurring
            ? $vevent("DTSTART:20351110T100000Z\r\nRRULE:FREQ=DAILY;COUNT=5") . $vevent("RECURRENCE-ID:20351111T100000Z\r\nDTSTART:20351111T120000Z")
            : $vevent('DTSTART:20351110T100000Z');

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\n{$vevents}END:VCALENDAR\r\n";
    }

    private function emailAlarm(string $uid, array $recipients, string $trigger = '-PT10M'): string {
        return "BEGIN:VALARM\r\nUID:$uid\r\nACTION:EMAIL\r\nSUMMARY:Reminder\r\nDESCRIPTION:Reminder\r\nTRIGGER:$trigger\r\n"
            . implode('', array_map(fn($recipient) => "ATTENDEE:mailto:$recipient\r\n", $recipients)) . "END:VALARM\r\n";
    }

    private function stored(): string {
        $object = $this->sabredb->calendarobjects->findOne(['uid' => self::UID]);
        $this->assertNotNull($object);

        return $object['calendardata'];
    }

    private function storedEmailAlarms(): array {
        $alarms = array_map(fn($vevent) => array_values($vevent->select('VALARM')), Reader::read($this->stored())->select('VEVENT'));

        return array_values(array_filter(array_merge(...$alarms), [EmailAlarms::class, 'isEmailAlarm']));
    }

    private function storedEmailAlarmAttendees(): array {
        return array_map(
            fn($alarm) => array_map(fn($attendee) => $attendee->getValue(), array_values($alarm->select('ATTENDEE'))),
            $this->storedEmailAlarms()
        );
    }
}
