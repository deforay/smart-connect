<?php

declare(strict_types=1);

// Names from remote laboratories reach the JavaScript of the dashboard views.
// This checks Js::value() and Js::text(), then scans every view for the shapes
// that paste a value into a JavaScript string without encoding it.

require dirname(__DIR__) . '/vendor/autoload.php';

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

// The views.
$root = dirname(__DIR__) . '/module';
$names = '(?:name|code|reason|regimen|geo_|facility|platform|machine|province|district|clinic|ageName)';
$encoded = '#^\(?\s*(?:\\\\?Application\\\\View\\\\Js::|TatReport::|json_encode\(|\$this->(?:translate|url|basePath|escapeJs)\()#';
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

    if (!preg_match_all('#<script\b[^>]*>(.*?)</script>#si', $src, $scripts, PREG_OFFSET_CAPTURE)) {
        continue;
    }
    foreach ($scripts[1] as [$js, $start]) {
        // An echo with quotes right around it.
        if (preg_match_all('#([\'"])<\?(?:php\s+echo|=)\s+((?:[^?]|\?(?!>))+?)\s*;?\s*\?>\1#s', $js, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[2] as [$expr, $offset]) {
                if (!preg_match($encoded, trim($expr))) {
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
echo "View JavaScript escaping checks passed for $scanned views.\n";
