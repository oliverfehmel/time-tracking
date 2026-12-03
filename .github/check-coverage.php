<?php

/*
 * Fails when the line coverage in a Clover report is below a minimum.
 *
 *   php bin/phpunit --coverage-clover var/coverage/clover.xml
 *   php .github/check-coverage.php var/coverage/clover.xml 97
 */

[, $file, $minimum] = $argv + [null, null, null];
if ($file === null || !is_numeric($minimum)) {
    fwrite(STDERR, "Usage: php .github/check-coverage.php <clover.xml> <minimum line coverage in %>\n");
    exit(2);
}

$xml = @simplexml_load_file($file);
if ($xml === false || !isset($xml->project->metrics)) {
    fwrite(STDERR, "No Clover report at $file\n");
    exit(2);
}

$metrics = $xml->project->metrics;
$lines   = (int) $metrics['statements'];
$covered = (int) $metrics['coveredstatements'];
if ($lines === 0) {
    fwrite(STDERR, "The report covers no lines\n");
    exit(2);
}

$coverage = 100 * $covered / $lines;
// Rounded down, so a value just below the minimum is never printed as the minimum itself
printf("Line coverage: %.2f %% (%d / %d lines), minimum %s %%\n", floor($coverage * 100) / 100, $covered, $lines, $minimum);
if ($coverage < (float) $minimum) {
    fwrite(STDERR, "Line coverage is below the minimum\n");
    exit(1);
}
