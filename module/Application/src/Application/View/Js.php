<?php

namespace Application\View;

/**
 * Writes PHP values into the JavaScript of a view.
 *
 * Names in the dashboard come from remote laboratories: facilities, sample
 * types, test reasons, regimens, provinces, machines. A name pasted into a
 * quoted JavaScript string ends the string at its first quote and runs the
 * rest as script. Js::value() writes a JavaScript literal instead, with the
 * quotes, angle brackets and ampersands escaped, so the value cannot end the
 * string or the script element.
 *
 * Highcharts before 9 reads some HTML in the text it draws, links included.
 * A name a chart shows goes through Js::text(), which escapes the HTML first.
 * Highcharts turns the entities back into characters when it draws the text.
 */
final class Js
{
    private const FLAGS = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Any value as a JavaScript literal: a string, number, array or null. */
    public static function value(mixed $value): string
    {
        $json = json_encode($value, self::FLAGS);

        return $json === false ? 'null' : $json;
    }

    /** Text a chart or the page shows, HTML-escaped, as a JavaScript string. */
    public static function text(mixed $value): string
    {
        // Highcharts 8 turns &#39; back into an apostrophe, not &#039;.
        $html = htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return self::value(str_replace('&#039;', '&#39;', $html));
    }
}
