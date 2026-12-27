<?php

namespace ESN\CalDAV;

use ESN\Utils\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\VObject\Reader;

/**
 * @medium
 */
class VideoConferencePluginTest extends \PHPUnit\Framework\TestCase {

    private $server;

    function setUp(): void {
        $this->server = new \Sabre\DAV\Server([]);
        $this->server->addPlugin(new VideoConferencePlugin());
    }

    function testShouldFlagTheCalendarObjectAsModifiedWhenAConferenceIsAdded() {
        $vCal = Reader::read($this->eventIcs('X-OPENPAAS-VIDEOCONFERENCE;VALUE=UNKNOWN:https://meet.example.com/room'));

        $modified = $this->emitCalendarObjectChange($vCal);

        $this->assertTrue($modified);
        $this->assertSame('https://meet.example.com/room', (string) $vCal->VEVENT->CONFERENCE);
    }

    function testShouldNotFlagTheCalendarObjectAsModifiedWhenThereIsNothingToDo() {
        $vCal = Reader::read($this->eventIcs('DESCRIPTION:No video conference here'));

        $modified = $this->emitCalendarObjectChange($vCal);

        $this->assertFalse($modified);
    }

    function testUnconfiguredPluginKeepsAnUntrustedVideoLink() {
        $vCal = Reader::read($this->eventIcs('X-OPENPAAS-VIDEOCONFERENCE:https://evil.test/room'));

        $this->emitCalendarObjectChange($vCal);

        $this->assertSame('https://evil.test/room', (string) $vCal->VEVENT->{'X-OPENPAAS-VIDEOCONFERENCE'});
    }

    static function scriptLinks() {
        return [
            'javascript video link' => ['X-OPENPAAS-VIDEOCONFERENCE:javascript:alert(document.cookie)'],
            'obfuscated javascript video link' => ['X-OPENPAAS-VIDEOCONFERENCE: JavaScript\t:alert(1)'],
            'escaped line feed in the scheme' => ['X-OPENPAAS-VIDEOCONFERENCE:java\nscript:alert(1)'],
            'escaped upper case line feed in the scheme' => ['X-OPENPAAS-VIDEOCONFERENCE:\Njavascript:alert(1)'],
            'escaped line feed in a conference' => ['CONFERENCE;VALUE=URI:java\nscript:alert(1)'],
            'javascript conference' => ['CONFERENCE;VALUE=URI:javascript:alert(1)'],
            'javascript video conference' => ['CONFERENCE;VALUE=URI;FEATURE=VIDEO:javascript:alert(1)'],
            'vbscript conference' => ['CONFERENCE;VALUE=URI:vbscript:msgbox(1)'],
            'data conference' => ['CONFERENCE;VALUE=URI:data:text/html,<script>alert(1)</script>'],
        ];
    }

    #[DataProvider('scriptLinks')]
    function testScriptLinksAreNeverStoredNorMirroredAsConference(string $scriptLink) {
        foreach ([null, 'https://meet.linagora.com'] as $trustedBase) {
            $vCal = Reader::read($this->eventIcs(str_replace('\t', "\t", $scriptLink)));

            $modified = $this->emitCalendarObjectChange($vCal, $trustedBase);

            $this->assertTrue($modified);
            $this->assertCount(0, $vCal->VEVENT->select('CONFERENCE'));
            $this->assertCount(0, $vCal->VEVENT->select('X-OPENPAAS-VIDEOCONFERENCE'));
        }
    }

    function testUnconfiguredPluginKeepsAPhoneBridgeConference() {
        $vCal = Reader::read($this->eventIcs('CONFERENCE;VALUE=URI;FEATURE=PHONE:tel:+33-1-23-45-67-89'));

        $this->emitCalendarObjectChange($vCal);

        $this->assertSame('tel:+33-1-23-45-67-89', (string) $vCal->VEVENT->CONFERENCE);
    }

    static function unconfiguredVideoBases() {
        return [
            'missing key' => [[]],
            'null value' => [['TRUSTED_VIDEO_URL_BASE' => null]],
            'empty string' => [['TRUSTED_VIDEO_URL_BASE' => '']]
        ];
    }

    #[DataProvider('unconfiguredVideoBases')]
    function testMissingNullAndEmptyVideoBasesLeaveLinksUntouched(array $settings) {
        $previous = getenv('TRUSTED_VIDEO_URL_BASE');
        putenv('TRUSTED_VIDEO_URL_BASE');
        Env::init($settings);

        try {
            $this->assertNull(Env::getString('TRUSTED_VIDEO_URL_BASE'));
            $this->server = new \Sabre\DAV\Server([]);
            $this->server->addPlugin(new VideoConferencePlugin(Env::getString('TRUSTED_VIDEO_URL_BASE')));
            $vCal = Reader::read($this->eventIcs('X-OPENPAAS-VIDEOCONFERENCE:https://evil.test/room'));

            $this->emitCalendarObjectChange($vCal);

            $this->assertSame('https://evil.test/room', (string) $vCal->VEVENT->{'X-OPENPAAS-VIDEOCONFERENCE'});
            $this->assertSame('https://evil.test/room', (string) $vCal->VEVENT->CONFERENCE);
        } finally {
            Env::reset();
            if ($previous === false) {
                putenv('TRUSTED_VIDEO_URL_BASE');
            } else {
                putenv('TRUSTED_VIDEO_URL_BASE=' . $previous);
            }
        }
    }

    function testConfiguredPluginKeepsTrustedAndRemovesUntrustedVideoLinks() {
        $trusted = Reader::read($this->eventIcs('X-OPENPAAS-VIDEOCONFERENCE:https://meet.linagora.com/room'));
        $untrusted = Reader::read($this->eventIcs('X-OPENPAAS-VIDEOCONFERENCE:https://meet.linagora.com.evil.test/room'));

        $this->emitCalendarObjectChange($trusted, 'https://meet.linagora.com');
        $modified = $this->emitCalendarObjectChange($untrusted, 'https://meet.linagora.com');

        $this->assertSame('https://meet.linagora.com/room', (string) $trusted->VEVENT->CONFERENCE);
        $this->assertTrue($modified);
        $this->assertCount(0, $untrusted->VEVENT->select('X-OPENPAAS-VIDEOCONFERENCE'));
        $this->assertCount(0, $untrusted->VEVENT->select('CONFERENCE'));
    }

    function testConfiguredPluginFiltersVideoConferenceBeforeItCanRecreateOpenPaasLink() {
        $vCal = Reader::read($this->eventIcs('CONFERENCE;VALUE=URI;FEATURE=VIDEO:https://evil.test/room'));

        $this->emitCalendarObjectChange($vCal, 'https://meet.linagora.com');

        $this->assertCount(0, $vCal->VEVENT->select('CONFERENCE'));
        $this->assertCount(0, $vCal->VEVENT->select('X-OPENPAAS-VIDEOCONFERENCE'));
    }

    static function videoLinksWhoseNameSabreRepairs() {
        return [
            ['..CONFERENCE;VALUE=URI;FEATURE=VIDEO:https://evil.test/room'],
            ['..X-OPENPAAS-VIDEOCONFERENCE:https://evil.test/room'],
        ];
    }

    #[DataProvider('videoLinksWhoseNameSabreRepairs')]
    function testConfiguredPluginFiltersAVideoLinkWhoseNameSabreRepaired(string $videoLink) {
        $vCal = Reader::read($this->eventIcs($videoLink));
        // what Sabre\CalDAV\Plugin::validateICalendar does before emitting calendarObjectChange
        $vCal->validate(\Sabre\VObject\Node::PROFILE_CALDAV | \Sabre\VObject\Node::REPAIR);

        $this->emitCalendarObjectChange($vCal, 'https://meet.linagora.com');

        $stored = Reader::read($vCal->serialize());
        $this->assertCount(0, $stored->VEVENT->select('CONFERENCE'));
        $this->assertCount(0, $stored->VEVENT->select('X-OPENPAAS-VIDEOCONFERENCE'));
    }

    function testTrustedVideoConferenceWhoseNameSabreRepairedIsMirroredAsOpenPaasLink() {
        $vCal = Reader::read($this->eventIcs('..CONFERENCE;VALUE=URI;FEATURE=VIDEO:https://meet.linagora.com/room'));
        $vCal->validate(\Sabre\VObject\Node::PROFILE_CALDAV | \Sabre\VObject\Node::REPAIR);

        $this->emitCalendarObjectChange($vCal, 'https://meet.linagora.com');

        $stored = Reader::read($vCal->serialize());
        $this->assertCount(1, $stored->VEVENT->select('CONFERENCE'));
        $this->assertSame('https://meet.linagora.com/room', (string) $stored->VEVENT->{'X-OPENPAAS-VIDEOCONFERENCE'});
    }

    // GHSA-7f3v-466j-qf9g
    function testAConferenceLeavingTheTrustedPathIsDropped() {
        $vCal = Reader::read($this->eventIcs('CONFERENCE;VALUE=URI;FEATURE=VIDEO:http://files.example.com:8080/a/../o'));

        $this->assertTrue($this->emitCalendarObjectChange($vCal, 'http://files.example.com:8080/a'));

        $stored = Reader::read($vCal->serialize());
        $this->assertCount(0, $stored->VEVENT->select('CONFERENCE'));
        $this->assertCount(0, $stored->VEVENT->select('X-OPENPAAS-VIDEOCONFERENCE'));
    }

    private function emitCalendarObjectChange($vCal, ?string $trustedBase = null): bool {
        if ($trustedBase !== null) {
            $this->server = new \Sabre\DAV\Server([]);
            $this->server->addPlugin(new VideoConferencePlugin($trustedBase));
        }
        $modified = false;
        $this->server->emit('calendarObjectChange', [
            new Request('PUT', '/calendars/user/cal/event.ics'),
            new Response(),
            $vCal,
            'calendars/user/cal',
            &$modified,
            true
        ]);

        return $modified;
    }

    private function eventIcs(string $extraProperty): string {
        return implode("\r\n", [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'BEGIN:VEVENT',
            'UID:simple-event',
            'DTSTART:20260322T090000Z',
            'DTEND:20260322T100000Z',
            'SUMMARY:Meeting',
            $extraProperty,
            'END:VEVENT',
            'END:VCALENDAR'
        ]);
    }
}
