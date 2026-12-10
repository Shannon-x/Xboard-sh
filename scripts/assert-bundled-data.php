<?php

/**
 * Build-time guard: data files the application reads at runtime must be inside the image.
 *
 * `.dockerignore` keeps tools, docs and frontend sources out of the image. A file the PHP
 * code reads from one of those directories then goes missing only in production, and code
 * that tolerates a missing file degrades silently: the access-stat service ranking shipped
 * with every site "(未归类)" because tools/access-lake/services.csv was not in the image.
 * Run inside the built image so the build fails instead.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Services\AccessStat\SiteClassifier;

$failures = [];

$path = __DIR__ . '/../tools/access-lake/services.csv';
$services = SiteClassifier::loadServices($path);
printf("[bundled-data] %s: %d entries\n", 'tools/access-lake/services.csv', count($services));
if (count($services) < 50) {
    $failures[] = 'tools/access-lake/services.csv is missing or nearly empty (check .dockerignore)';
}
foreach (['youtube.com', 'telegram.org'] as $site) {
    if (!isset($services[$site])) {
        $failures[] = "tools/access-lake/services.csv has no entry for {$site}";
    }
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "[bundled-data] FATAL: {$failure}\n");
    }
    exit(1);
}
