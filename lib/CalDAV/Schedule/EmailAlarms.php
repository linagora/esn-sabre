<?php

namespace ESN\CalDAV\Schedule;

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property;
use Sabre\VObject\StringUtil;

/**
 * The EMAIL alarms of an event: the platform mails each of their ATTENDEE, from its own address.
 */
final class EmailAlarms {
    /**
     * Any ACTION counts: sabre/vobject and the alarm service do not pick the same one when an alarm has several.
     * So does one that sabre turns into EMAIL when it repairs the object on a later PUT.
     */
    public static function isEmailAlarm($alarm): bool {
        foreach ($alarm->select('ACTION') as $action) {
            if (strcasecmp(StringUtil::convertToUTF8((string) $action->getValue()), 'EMAIL') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drops the properties of the alarms whose name is invalid: sabre repairs it on a later PUT, and
     * "..ATTENDEE" or "..ACTION" would then become the ATTENDEE or the ACTION no filter has seen.
     */
    public static function dropMisnamedProperties(VCalendar $calendar): void {
        foreach (self::alarms($calendar) as $alarm) {
            foreach ($alarm->children() as $child) {
                if ($child instanceof Property && !preg_match('/^[A-Z0-9-]+$/Di', (string) $child->name)) {
                    $alarm->remove($child);
                }
            }
        }
    }

    public static function removeFrom(VCalendar $calendar): void {
        foreach (self::emailAlarms($calendar) as $alarm) {
            $alarm->parent->remove($alarm);
        }
    }

    /**
     * Keeps the alarms naming the recipient, for them only.
     *
     * @param string[] $recipientAddresses
     */
    public static function keepForRecipient(VCalendar $calendar, array $recipientAddresses): void {
        foreach (self::emailAlarms($calendar) as $alarm) {
            if (!self::addressTo($alarm, $recipientAddresses)) {
                $alarm->parent->remove($alarm);
            }
        }
    }

    /**
     * Drops every other ATTENDEE than the recipient.
     *
     * @param string[] $recipientAddresses
     * @return bool whether the alarm names the recipient
     */
    public static function addressTo($alarm, array $recipientAddresses): bool {
        $recipientAddresses = array_map('strtolower', $recipientAddresses);
        foreach ($alarm->select('ATTENDEE') as $attendee) {
            if (!in_array(strtolower((string) CalendarObjectHelper::calendarAddress($attendee)), $recipientAddresses, true)) {
                $alarm->remove($attendee);
            }
        }

        return (bool) $alarm->select('ATTENDEE');
    }

    public static function isIn(VCalendar $calendar): bool {
        return (bool) self::emailAlarms($calendar);
    }

    /**
     * @return string[] the calendar addresses its EMAIL alarms name
     */
    public static function addressesIn(VCalendar $calendar): array {
        $attendees = array_merge(...array_map(fn($alarm) => $alarm->select('ATTENDEE'), array_values(self::emailAlarms($calendar))));

        return array_values(array_unique(array_filter(array_map([CalendarObjectHelper::class, 'calendarAddress'], $attendees))));
    }

    private static function emailAlarms(VCalendar $calendar): array {
        return array_filter(self::alarms($calendar), [self::class, 'isEmailAlarm']);
    }

    private static function alarms(VCalendar $calendar): array {
        $components = array_merge(...array_map(fn($component) => $component->getComponents(), array_values($calendar->getComponents())));

        return array_filter($components, fn($component) => $component->name === 'VALARM');
    }
}
