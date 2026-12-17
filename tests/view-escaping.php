<?php

declare(strict_types=1);

// Names from remote laboratories reach the HTML and JavaScript of the views.
// This checks Js::value(), Js::text() and the option-list builder, then scans
// every view for values written into a JavaScript string or into the page
// without escaping.

require dirname(__DIR__) . '/vendor/autoload.php';

use Application\Service\CommonService;
use Application\View\Js;

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void {
    if (!$ok) {
        $failures[] = $what;
    }
};

// Js::value() and Js::text().
$name = "O'Neil </script><script>alert(1)</script> & \"Sons\"";
$value = Js::value($name);
$check(!str_contains($value, "'") && !str_contains($value, '<') && !str_contains($value, '&'), "Js::value leaves a quote, < or &: $value");
$check(json_decode($value) === $name, 'Js::value does not decode back to the name');
$text = Js::text('<a href="javascript:alert(1)">x</a>');
$check(json_decode($text) === '&lt;a href=&quot;javascript:alert(1)&quot;&gt;x&lt;/a&gt;', "Js::text does not HTML-escape: $text");
$check(Js::text("O'Neil & Sons") === '"O\u0026#39;Neil \u0026amp; Sons"', 'Js::text does not use the apostrophe entity Highcharts 8 decodes: ' . Js::text("O'Neil & Sons"));
$check(Js::value("bad \xB1 byte") === '"bad \\ufffd byte"', 'Js::value drops a name with a bad UTF-8 byte');
$check(Js::value(5) === '5' && Js::value(null) === 'null' && Js::value(['a', 1]) === '["a",1]', 'Js::value changes numbers, null or arrays');

// The option lists built for the filters.
$options = (new ReflectionClass(CommonService::class))->newInstanceWithoutConstructor()
    ->generateSelectOptions(["1' onmouseover='x" => '<img src=x onerror=alert(1)> & Co'], [], '<b>All</b>');
$check(!str_contains($options, '<img') && !str_contains($options, '<b>') && !str_contains($options, "1' onmouseover"), "generateSelectOptions leaves markup in: $options");
$check(str_contains($options, '&lt;img src=x onerror=alert(1)&gt; &amp; Co'), "generateSelectOptions loses the name: $options");

// The views.
$root = dirname(__DIR__) . '/module';
$names = '(?:name|code|reason|regimen|geo_|facility|platform|machine|province|district|clinic|ageName)';
$encoded = '#^\(?\s*(?:\\\\?Application\\\\View\\\\Js::|TatReport::|json_encode\(|\$this->(?:translate|url|basePath|escapeJs)\()#';
// Helpers and functions whose output is already safe in HTML, or is a number.
$htmlSafe = '#^\(?\s*(?:\$this->(?:escapeHtml|escapeHtmlAttr|escapeJs|escapeUrl|escapeCss|translate|url|basePath|headTitle|headLink|headScript|headMeta|inlineScript|doctype|content|layout|partial|form|formRow|formElement|formLabel|formHidden|flashMessenger|humanReadableDateFormat)\(|htmlspecialchars|htmlentities|\\\\?Application\\\\View\\\\Js::|TatReport::|json_encode|\(int\)|\(float\)|intval|floatval|round|number_format|count\(|date\(|ceil|floor|abs|base64_encode|urlencode|rawurlencode|implode\(|get_class|\$this->content\b|\$common->(?:prettyJson|generateSelectOptions)\()#';
// Variables that hold markup on purpose: the menus, whole AJAX responses, and
// markup a view builds with its names already escaped.
$markup = '#^\$(adminMenu|dataManagementMenu|eidMenu|snapshotMenu|vlMenu|response|result|file|sType|statName|statValue|color)$#';
// A ternary whose results are both literals prints fixed text or markup.
$lit = '(?:\'[^\']*\'|"[^"]*"|-?\d+(?:\.\d+)?)';
$literalTernary = '#\?\s*' . $lit . '\s*:\s*' . $lit . '\s*\)?$#s';
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$scanned = 0;
foreach ($files as $file) {
    $path = (string) $file;
    if (!str_ends_with($path, '.phtml')) {
        continue;
    }
    $scanned++;
    $src = (string) file_get_contents($path);
    $short = substr($path, strlen($root) + 1);
    $lineOf = static fn(int $offset): int => substr_count($src, "\n", 0, $offset) + 1;

    // A JavaScript string built in PHP from quote characters.
    if (preg_match_all('#(?:"\'"|\'"\')\s*\.|\.\s*(?:"\'"|\'"\')#', $src, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [, $offset]) {
            $line = substr($src, strrpos(substr($src, 0, $offset), "\n") ?: 0, 200);
            if (preg_match('#^\s*(//|\*|\#)#', trim($line, "\n"))) {
                continue;
            }
            $check(false, "$short:{$lineOf($offset)} builds a JavaScript string from quotes; use Js::text() or Js::value()");
        }
    }

    // Markup built in PHP with a name field pasted in raw.
    foreach (explode("\n", $src) as $n => $line) {
        if (preg_match('#^\s*(//|\*|\#)#', $line) || !preg_match('#[\'"][^\'"]*<[a-zA-Z]#', $line)) {
            continue;
        }
        if (preg_match('#\.\s*(?:ucwords\(|ucfirst\(|trim\(|strtoupper\()*\$[a-zA-Z_]+\[[\'"][a-zA-Z_]*' . $names . '[a-zA-Z_]*[\'"]\]#i', $line)) {
            $check(false, "$short:" . ($n + 1) . " builds markup with a raw name; escape it with \$this->escapeHtml()");
        }
    }

    // Every echo outside script elements is escaped, except fixed markup.
    $mask = preg_replace_callback('#<script\b[^>]*>.*?</script>#si', static fn($m) => preg_replace('/[^\n]/', ' ', $m[0]), $src);
    if (preg_match_all('#<\?(?:php\s+echo|=)\s*((?:[^?]|\?(?!>))+?)\s*;?\s*\?>#s', $mask, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as [$expr, $offset]) {
            $expr = trim($expr);
            // translate() returns its argument unchanged when no translation
            // exists, so only a translated literal is safe as it is.
            $translatesData = preg_match('#^\$this->translate\(#', $expr) && !preg_match('#^\$this->translate\((?:\'[^\']*\'|"[^"$]*")\)$#', $expr);
            if (!$translatesData && (str_contains($expr, ';') || preg_match($htmlSafe, $expr) || preg_match($markup, $expr) || preg_match($literalTernary, $expr))) {
                continue;
            }
            $check(false, "$short:{$lineOf($offset)} echoes $expr into the page without escaping");
        }
    }

    if (!preg_match_all('#<script\b[^>]*>(.*?)</script>#si', $src, $scripts, PREG_OFFSET_CAPTURE)) {
        continue;
    }
    foreach ($scripts[1] as [$js, $start]) {
        // An echo with quotes right around it.
        if (preg_match_all('#([\'"])<\?(?:php\s+echo|=)\s+((?:[^?]|\?(?!>))+?)\s*;?\s*\?>\1#s', $js, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[2] as [$expr, $offset]) {
                $translatesData = preg_match('#^\$this->translate\(#', trim($expr)) && !preg_match('#^\$this->translate\((?:\'[^\']*\'|"[^"$]*")\)$#', trim($expr));
                if ($translatesData || !preg_match($encoded, trim($expr))) {
                    $check(false, "$short:{$lineOf($start + $offset)} echoes " . trim($expr) . " into a quoted JavaScript string");
                }
            }
        }
        // A name field echoed into the script without encoding.
        if (preg_match_all('#<\?(?:php\s+echo|=)\s+((?:[^?]|\?(?!>))+?)\s*;?\s*\?>#s', $js, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$expr, $offset]) {
                $expr = trim($expr);
                if (!preg_match($encoded, $expr) && preg_match('#\\[\'[a-zA-Z_]*' . $names . '[a-zA-Z_]*\'\\]#i', $expr)) {
                    $check(false, "$short:{$lineOf($start + $offset)} echoes $expr into JavaScript without encoding");
                }
            }
        }
    }
}
$check($scanned > 100, "only $scanned views were scanned");

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n" . count($failures) . " problem(s)\n");
    exit(1);
}
echo "View escaping checks passed for $scanned views.\n";
