<?php

namespace ESN\Utils;

use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property;

/**
 * The properties named like an iCalendar component, such as a "VEVENT:x" or "VALARM:x" line.
 *
 * Component::select('VEVENT') and $vCalendar->VEVENT return them next to the actual components,
 * so that scheduling, publishing and the sabre iTIP broker would use them as events or alarms,
 * and fail. They carry no meaning in RFC 5545: they are dropped before anything else reads the
 * object being written.
 */
class ComponentNamedProperties {

    /**
     * Removes these properties from the component and all its sub-components, in place.
     *
     * @return bool whether a property was removed
     */
    public static function removeFrom(Component $component): bool {
        $removedFromSubComponents = array_map(
            fn(Component $subComponent) => self::removeFrom($subComponent),
            $component->getComponents()
        );

        $properties = array_filter($component->children(), fn($child) => self::isNamedLikeAComponent($child));
        if ($properties) {
            // Sabre's name repair can turn "..VEVENT" into a VEVENT that remove() cannot find.
            RepairedNameIndex::refresh($component);
            array_walk($properties, fn(Property $property) => $component->remove($property));
        }

        return $properties || in_array(true, $removedFromSubComponents, true);
    }

    private static function isNamedLikeAComponent($child): bool {
        return $child instanceof Property && isset(VCalendar::$componentMap[strtoupper((string) $child->name)]);
    }
}
