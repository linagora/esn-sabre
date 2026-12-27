<?php

namespace ESN\Utils;

/**
 * A link that runs a script or embeds a document when a client opens it.
 */
final class ScriptLink {
    private static array $SCRIPT_SCHEMES = ['javascript', 'vbscript', 'data'];

    private function __construct() {
    }

    static function matches(string $url): bool {
        return in_array(self::schemeOf($url), self::$SCRIPT_SCHEMES, true);
    }

    /**
     * The scheme a browser resolves: it ignores leading and trailing C0 controls and spaces,
     * and every tab and newline, so "  Java\tScript:" still runs a script.
     *
     * A URI value keeps its iCalendar escapes, which other readers of the event decode:
     * they read "java\nscript:", written with a backslash, as the same link.
     */
    private static function schemeOf(string $url): ?string {
        $url = preg_replace_callback('/\\\\([\\\\nN,;"])/', fn($match) => strtolower($match[1]) === 'n' ? "\n" : $match[1], $url);
        $url = str_replace(["\t", "\n", "\r"], '', trim($url, "\x00..\x20"));

        return preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $matches) ? strtolower($matches[1]) : null;
    }
}
