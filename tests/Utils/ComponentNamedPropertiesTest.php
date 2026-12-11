<?php

namespace ESN\Utils;

use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

class ComponentNamedPropertiesTest extends TestCase {

    function testRemovesThePropertiesAtEveryLevelAndKeepsTheComponents() {
        $vCal = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nVEVENT:x\r\nVTODO:x\r\nBEGIN:VEVENT\r\nUID:a\r\n"
            . "VALARM:x\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nVALARM:x\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");

        $this->assertTrue(ComponentNamedProperties::removeFrom($vCal));

        $this->assertInstanceOf(VEvent::class, $vCal->VEVENT);
        $this->assertSame(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:a\r\n"
            . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
            $vCal->serialize()
        );
    }

    function testRemovesThePropertiesOfAJCalObject() {
        $vCal = Reader::readJson('["vcalendar",[["version",{},"text","2.0"],["vevent",{},"unknown","x"]],'
            . '[["vevent",[["uid",{},"text","a"],["valarm",{},"unknown","x"]],[]]]]');

        $this->assertTrue(ComponentNamedProperties::removeFrom($vCal));

        $this->assertSame(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:a\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
            $vCal->serialize()
        );
    }

    function testLeavesAnObjectWithoutSuchPropertyUntouched() {
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nX-VEVENT:x\r\nBEGIN:VEVENT\r\nUID:a\r\nSUMMARY:VEVENT:x\r\n"
            . "END:VEVENT\r\nEND:VCALENDAR\r\n";
        $vCal = Reader::read($ics);

        $this->assertFalse(ComponentNamedProperties::removeFrom($vCal));
        $this->assertSame($ics, $vCal->serialize());
    }
}
