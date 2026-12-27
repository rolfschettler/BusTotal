<?php

/*
 * Baut postal-codes.php aus den Dateien von GeoNames (nur nötig, wenn die Liste erneuert werden soll, ohne Laravel lauffähig):
 *
 *   1. DE.zip, AT.zip und CH.zip von https://download.geonames.org/export/zip/ laden und entpacken
 *   2. php resources/geo/build.php <Ordner mit DE.txt, AT.txt und CH.txt>
 *
 * Quelle: GeoNames (https://www.geonames.org), Lizenz CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/), Nennung ist Pflicht.
 * Eine Postleitzahl hat dort mehrere Zeilen (je Ortsname eine). Gespeichert wird die Mitte, je Achse der mittlere Wert (Median): Ein
 * einzelner falsch verorteter Name verschiebt sie so nicht.
 */

$dir = rtrim($argv[1] ?? '', '/\\');
$median = function (array $v): float {
    sort($v);
    $n = count($v);

    return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
};

$out = "<?php\n\n// Erzeugt von build.php, nicht von Hand ändern. Mitte der Postleitzahlgebiete: Land => PLZ => [Breite, Länge].\n"
    ."// Quelle: GeoNames (https://www.geonames.org), CC BY 4.0 (https://creativecommons.org/licenses/by/4.0/), bearbeitet: je PLZ zusammengefasst.\n// Stand der Daten: "
    .date('Y-m-d', filemtime("$dir/DE.txt"))."\nreturn [\n";
foreach (['DEU' => ['DE', 5], 'AUT' => ['AT', 4], 'CHE' => ['CH', 4]] as $country => [$file, $digits]) {
    $points = [];
    foreach (file("$dir/$file.txt", FILE_IGNORE_NEW_LINES) ?: exit("$dir/$file.txt fehlt\n") as $line) {
        $c = explode("\t", $line);
        if (preg_match('/^\d{'.$digits.'}$/', $c[1]) && is_numeric($c[9] ?? null) && is_numeric($c[10] ?? null)) {
            $points[$c[1]][] = [(float) $c[9], (float) $c[10]];
        }
    }
    ksort($points, SORT_STRING);
    $out .= "    '$country' => [\n";
    foreach ($points as $code => $p) {
        $out .= sprintf("        '%s' => [%.3F, %.3F],\n", $code, $median(array_column($p, 0)), $median(array_column($p, 1)));
    }
    $out .= "    ],\n";
    echo $country, ': ', count($points), " Postleitzahlen\n";
}
file_put_contents(__DIR__.'/postal-codes.php', $out."];\n");
