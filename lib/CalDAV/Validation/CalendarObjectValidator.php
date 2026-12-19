<?php

namespace ESN\CalDAV\Validation;

use Sabre\DAV\Exception\BadRequest;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\Property;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Property\ICalendar\Recur;
use Sabre\VObject\Recur\RRuleIterator;

class CalendarObjectValidator {
    /**
     * Frequencies the recurrence iterator steps through: SECONDLY and MINUTELY are not
     * (linagora/sabre-vobject#31).
     */
    private const SUPPORTED_FREQUENCIES = ['HOURLY', 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    function validate(VCalendar $vCalendar) {
        $this->validateUids($vCalendar);
        $this->validateRRules($vCalendar);
        $this->validateRecurrenceIds($vCalendar);
        $this->validateExDates($vCalendar);
    }

    /**
     * Unlike validate(), runs on every write whatever the Prefer header: an
     * event ending before it starts is stored with a lastoccurence earlier than
     * its firstoccurence, and time-range queries covering its start miss it.
     */
    function validateEventDates(VCalendar $vCalendar) {
        foreach ($this->vevents($vCalendar) as $vevent) {
            // Type-check each date whenever present: scheduling reads DTSTART of
            // events without DTEND too, and fails with an Error on a non date one.
            $dtStart = $this->optionalDateTimeProperty($vevent, 'DTSTART');
            $dtEnd = $this->optionalDateTimeProperty($vevent, 'DTEND');

            if ($dtStart && $dtEnd) {
                $this->assertDtEndNotBeforeDtStart($dtStart, $dtEnd);
            }
        }
    }

    /**
     * Also runs on every write, iTIP deliveries included: RFC 5545 §3.3.10 only allows
     * BYWEEKNO in a YEARLY rule. It is ignored in a DAILY one, which then recurs every day.
     *
     * @param callable(): ?VCalendar ...$references calendar objects already stored with such rules:
     *        $vCalendar may hold as many as one of them. Only read when it holds some.
     */
    function validateDailyRules(VCalendar $vCalendar, callable ...$references): void {
        $count = $this->countDailyRulesWithWeekNumbers($vCalendar);
        if ($count === 0) {
            return;
        }

        foreach ($references as $reference) {
            $stored = $reference();
            if ($stored && $this->countDailyRulesWithWeekNumbers($stored) >= $count) {
                return;
            }
        }

        $this->fail('BYWEEKNO MUST NOT be used in an RRULE or EXRULE when FREQ is DAILY');
    }

    private function countDailyRulesWithWeekNumbers(VCalendar $vCalendar): int
    {
        $count = 0;
        foreach ($this->vevents($vCalendar) as $vevent) {
            foreach (array_merge($vevent->select('RRULE'), $vevent->select('EXRULE')) as $rule) {
                $parts = $rule instanceof Recur ? $rule->getParts() : [];
                if (($parts['FREQ'] ?? null) === 'DAILY' && isset($parts['BYWEEKNO'])) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function optionalDateTimeProperty(Component $vevent, string $name): ?DateTimeProperty
    {
        return isset($vevent->$name) ? $this->assertDateTimeProperty($vevent->$name) : null;
    }

    private function assertDtEndNotBeforeDtStart(DateTimeProperty $dtStart, DateTimeProperty $dtEnd): void
    {
        // RFC 5545 §3.6.1 requires DTEND to be later than DTSTART; an equal
        // DTEND is still accepted as clients use it for instantaneous events.
        // Compare instants, as DTSTART and DTEND may use different timezones.
        if ($dtEnd->getDateTime()->getTimestamp() < $dtStart->getDateTime()->getTimestamp()) {
            $this->fail('DTEND must not be before DTSTART');
        }
    }

    private function validateRRules(VCalendar $vCalendar): void
    {
        foreach ($this->vevents($vCalendar) as $vevent) {
            if (!isset($vevent->RRULE)) {
                continue;
            }

            // RFC 5545 §3.6.1: a VEVENT carrying RRULE MUST also carry DTSTART
            // (the recurrence set is computed from it). Reject explicitly rather
            // than silently skipping and relying on upstream Sabre validation.
            if (!isset($vevent->DTSTART)) {
                $this->fail('VEVENT with RRULE MUST have a DTSTART property');
            }

            $dtStart = $this->assertDateTimeProperty($vevent->DTSTART);
            foreach ($vevent->select('RRULE') as $rrule) {
                $this->validateRRule($rrule->getParts(), $dtStart);
            }
        }
    }

    /**
     * RFC 5545 §3.6.1: UID is required. Overrides are tied to their master by UID, and
     * an empty one cannot be expanded (VCalendar::expand throws).
     */
    private function validateUids(VCalendar $vCalendar): void
    {
        foreach ($this->vevents($vCalendar) as $vevent) {
            if (!isset($vevent->UID) || trim((string) $vevent->UID) === '') {
                $this->fail('VEVENT MUST have a non-empty UID property');
            }
        }
    }

    private function validateRRule(array $parts, DateTimeProperty $dtStart): void
    {
        $frequency = $parts['FREQ'] ?? null;
        if (!is_string($frequency) || !in_array(strtoupper($frequency), self::SUPPORTED_FREQUENCIES, true)) {
            $this->fail('RRULE FREQ must be one of ' . implode(', ', self::SUPPORTED_FREQUENCIES));
        }

        if (isset($parts['COUNT']) && isset($parts['UNTIL'])) {
            $this->fail('COUNT and UNTIL MUST NOT both be present in the same RRULE');
        }

        if (isset($parts['UNTIL'])) {
            $this->validateRRuleUntil($parts['UNTIL'], $dtStart);
        }

        $this->assertRRuleIterable($parts, $dtStart);
    }

    /**
     * Parse the rule the way expansion does, so that every part the recurrence
     * iterator refuses (COUNT=0, unknown part, out of range BY* value, ...) is
     * rejected instead of stored as an event that cannot be expanded.
     */
    private function assertRRuleIterable(array $parts, DateTimeProperty $dtStart): void
    {
        try {
            new RRuleIterator($parts, $dtStart->getDateTime());
        } catch (InvalidDataException $e) {
            $this->fail('Invalid RRULE: '.$e->getMessage());
        }
    }

    private function validateRRuleUntil($until, DateTimeProperty $dtStart): void
    {
        if (is_array($until)) {
            $this->fail('UNTIL MUST be a single '.DateLikeValue::DATE.' or '.DateLikeValue::DATE_TIME.' value');
        }

        $untilValue = DateLikeValue::fromUntil($until);
        $dtStartValue = DateLikeValue::fromProperty($dtStart);

        $this->assertKnownDateLikeValue($untilValue);
        $this->assertValidDateLike($untilValue);
        $this->assertSameValueType($untilValue, $dtStartValue);
        $this->assertRRuleUntilDateTimeForm($untilValue, $dtStartValue);
    }

    private function assertRRuleUntilDateTimeForm(DateLikeValue $untilValue, DateLikeValue $dtStartValue): void
    {
        // RFC 5545 requires UTC UNTIL for UTC or TZID DTSTART values, unlike
        // RECURRENCE-ID/EXDATE where this validator enforces matching forms.
        if (!$untilValue->isDateTime()) {
            return;
        }

        if ($dtStartValue->requiresUtcUntil()) {
            if (!$untilValue->isUtc()) {
                $this->fail('UNTIL date-time form ('.$untilValue->form().') must be UTC when DTSTART date-time form is '.$dtStartValue->form());
            }

            return;
        }

        if ($untilValue->form() !== $dtStartValue->form()) {
            $this->fail('UNTIL date-time form ('.$untilValue->form().') must match DTSTART date-time form ('.$dtStartValue->form().')');
        }
    }

    private function validateRecurrenceIds(VCalendar $vCalendar): void
    {
        $mastersByUid = $this->mastersByUid($vCalendar);
        $seenRecurrenceIds = [];

        foreach ($this->vevents($vCalendar) as $vevent) {
            if (!isset($vevent->{'RECURRENCE-ID'})) {
                continue;
            }

            $uid = (string)$vevent->UID;
            $master = $mastersByUid[$uid] ?? null;
            $recurrenceId = $this->assertDateTimeProperty($vevent->{'RECURRENCE-ID'});

            $this->assertRecurringMasterExists($uid, $master);

            if (isset($master->DTSTART)) {
                $this->assertSameDateTimePropertyShape($recurrenceId, $this->assertDateTimeProperty($master->DTSTART));
            }

            $this->assertUniqueRecurrenceId($uid, $recurrenceId, $seenRecurrenceIds);
        }
    }

    private function validateExDates(VCalendar $vCalendar): void
    {
        foreach ($this->vevents($vCalendar) as $vevent) {
            if (!isset($vevent->EXDATE)) {
                continue;
            }

            // EXDATE only has meaning relative to the recurrence set anchored on
            // DTSTART. A VEVENT with EXDATE but no DTSTART is invalid (RFC 5545
            // §3.6.1); reject it explicitly rather than silently skipping.
            if (!isset($vevent->DTSTART)) {
                $this->fail('VEVENT with EXDATE MUST have a DTSTART property');
            }

            $dtStart = $this->assertDateTimeProperty($vevent->DTSTART);
            foreach ($vevent->select('EXDATE') as $exDate) {
                $this->assertSameDateTimePropertyShape($this->assertDateTimeProperty($exDate), $dtStart);
            }
        }
    }

    private function mastersByUid(VCalendar $vCalendar): array
    {
        $mastersByUid = [];

        foreach ($this->vevents($vCalendar) as $vevent) {
            if (isset($vevent->{'RECURRENCE-ID'})) {
                continue;
            }

            $mastersByUid[(string)$vevent->UID] = $vevent;
        }

        return $mastersByUid;
    }

    /**
     * select() also returns properties named VEVENT (kept by Sabre's REPAIR as
     * Property\Unknown), which carry no sub-properties to validate.
     */
    private function vevents(VCalendar $vCalendar): array
    {
        return array_values(array_filter(
            $vCalendar->select('VEVENT'),
            fn($vevent) => $vevent instanceof Component
        ));
    }

    /**
     * Sabre's REPAIR keeps date properties carrying another VALUE type (e.g.
     * DTEND;VALUE=DURATION or DTSTART;VALUE=PERIOD) under a non date-time class.
     */
    private function assertDateTimeProperty(Property $property): DateTimeProperty
    {
        if (!$property instanceof DateTimeProperty) {
            $this->fail($property->name.' value type ('.$property->getValueType().') must be '.DateLikeValue::DATE.' or '.DateLikeValue::DATE_TIME);
        }

        return $property;
    }

    private function isRecurringMaster($vevent): bool
    {
        return isset($vevent->RRULE) || isset($vevent->RDATE);
    }

    private function assertRecurringMasterExists($uid, $master): void
    {
        if (!$master || !$this->isRecurringMaster($master)) {
            $this->fail('RECURRENCE-ID override for UID '.$uid.' has no matching recurring master VEVENT (same UID with RRULE or RDATE)');
        }
    }

    private function assertUniqueRecurrenceId($uid, DateTimeProperty $recurrenceId, array &$seenRecurrenceIds): void
    {
        $key = $uid.'|'.$this->dateTimePropertyKey($recurrenceId);
        if (isset($seenRecurrenceIds[$key])) {
            $this->fail('Duplicate RECURRENCE-ID '.$this->displayDateTimePropertyValue($recurrenceId).' for UID '.$uid);
        }

        $seenRecurrenceIds[$key] = true;
    }

    private function assertSameDateTimePropertyShape(DateTimeProperty $property, DateTimeProperty $dtStart): void
    {
        $this->assertSamePropertyValueType($property, $dtStart);
        $this->assertValidDateLikeParts($property);

        if ($property->getValueType() !== DateLikeValue::DATE_TIME) {
            return;
        }

        $this->assertSameDateTimeForm($property, $dtStart);
    }

    private function assertSamePropertyValueType(DateTimeProperty $property, DateTimeProperty $dtStart): void
    {
        $this->assertSameValueType(DateLikeValue::fromProperty($property), DateLikeValue::fromProperty($dtStart));
    }

    private function assertSameValueType(DateLikeValue $value, DateLikeValue $dtStartValue): void
    {
        if ($value->valueType() !== $dtStartValue->valueType()) {
            $this->fail($value->name().' value type ('.$value->valueType().') must match DTSTART value type ('.$dtStartValue->valueType().')');
        }
    }

    private function assertValidDateLikeParts(DateTimeProperty $property): void
    {
        foreach ($property->getParts() as $value) {
            $this->assertValidDateLike(DateLikeValue::fromProperty($property, $value));
        }
    }

    private function assertSameDateTimeForm(DateTimeProperty $property, DateTimeProperty $dtStart): void
    {
        // INTENTIONALLY STRICTER THAN RFC 5545: for RECURRENCE-ID and EXDATE the
        // RFC only requires the same *value type* as DTSTART, so two different but
        // valid zones (e.g. DTSTART TZID=Europe/Paris and EXDATE TZID=Europe/Berlin,
        // or a UTC override of a TZID master) are technically legal. We deliberately
        // require the exact same date-time form (identical TZID, UTC, or FLOATING)
        // because the regressions this validator guards against (see #1089) produce
        // a RECURRENCE-ID/EXDATE in the wrong timezone form while keeping a valid
        // value type. This can reject interoperable third-party clients that legally
        // use a different-but-equivalent zone; that trade-off is accepted to protect
        // first-party (Twake) traffic.
        $dtStartValue = DateLikeValue::fromProperty($dtStart);
        foreach ($property->getParts() as $value) {
            $propertyValue = DateLikeValue::fromProperty($property, $value);

            if ($propertyValue->form() !== $dtStartValue->form()) {
                $this->fail($propertyValue->name().' date-time form ('.$propertyValue->form().') must match DTSTART date-time form ('.$dtStartValue->form().')');
            }
        }
    }

    private function assertKnownDateLikeValue(DateLikeValue $value): void
    {
        if (!$value->isKnown()) {
            $this->fail($value->name().' value ('.$value->value().') must be a valid '.DateLikeValue::DATE.' or '.DateLikeValue::DATE_TIME.' value');
        }
    }

    private function assertValidDateLike(DateLikeValue $value): void
    {
        if (!$value->isValid()) {
            $this->fail($value->name().' value ('.$value->value().') is not a valid '.$value->valueType().' value');
        }
    }

    private function dateTimePropertyKey(DateTimeProperty $property): string
    {
        return DateLikeValue::fromProperty($property)->form().'|'.implode(',', $property->getParts());
    }

    private function displayDateTimePropertyValue(DateTimeProperty $property): string
    {
        try {
            return implode(',', $property->getJsonValue());
        } catch (\Throwable) {
            return $property->getValue();
        }
    }

    private function fail($message): void
    {
        throw new BadRequest('Validation error in iCalendar (RFC 5545: '.$message.')');
    }
}
