<?php
/** The PHP and browser travel estimates must agree, and never cross water by car. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/inc/travel.php';

$beaches = [
    'escambron' => ['lat' => 18.4669, 'lng' => -66.0899, 'municipality' => 'San Juan', 'access_label' => 'Paid parking lot'],
    'luquillo' => ['lat' => 18.3828, 'lng' => -65.7298, 'municipality' => 'Luquillo', 'access_label' => ''],
    'crash-boat' => ['lat' => 18.4587, 'lng' => -67.1640, 'municipality' => 'Aguadilla', 'access_label' => 'Road & parking'],
    'flamenco' => ['lat' => 18.3280, 'lng' => -65.3153, 'municipality' => 'Culebra', 'access_label' => 'Road & parking'],
    'icacos' => ['lat' => 18.3836, 'lng' => -65.5913, 'municipality' => 'Fajardo', 'access_label' => 'Boat only'],
    'no-pin' => ['lat' => 0, 'lng' => 0, 'municipality' => 'Ponce', 'access_label' => ''],
];
$cases = $expected = [];
foreach (array_keys(travelBases()) as $base) {
    foreach ($beaches as $beach) {
        $access = beachAccessProfile($beach);
        $cases[] = [$base, ['lat' => $beach['lat'], 'lng' => $beach['lng'], 'island' => $access['island'], 'boatOnly' => $access['boat_only']]];
        $expected[] = travelEstimate($base, $beach);
    }
}
$script = 'const t=require(process.argv[1]);const i=JSON.parse(require("fs").readFileSync(0,"utf8"));'
    . 'process.stdout.write(JSON.stringify(i.cases.map(c=>t.estimate(i.config,c[0],c[1]))));';
$process = proc_open(['node', '-e', $script, PUBLIC_ROOT . '/assets/js/beach-travel.js'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
fwrite($pipes[0], json_encode(['config' => travelClientConfig(), 'cases' => $cases]));
fclose($pipes[0]);
$actual = json_decode((string) stream_get_contents($pipes[1]), true);
proc_close($process);

$fail = static function (string $message): void { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
foreach ($expected as $i => $row) {
    if ($row != ($actual[$i] ?? null)) {
        $fail('PHP and JS differ for ' . json_encode($cases[$i]) . ': ' . json_encode([$row, $actual[$i] ?? null]));
    }
}
foreach (['flamenco', 'icacos'] as $name) {
    $row = travelEstimate('san-juan', $beaches[$name]);
    if ($row['kind'] !== 'crossing' || $row['min'] !== null) { $fail("{$name} must not get a drive time from San Juan"); }
}
if (travelEstimate('culebra', $beaches['flamenco'])['kind'] !== 'drive') { $fail('Flamenco is a drive once on Culebra'); }
if (travelEstimate(null, $beaches['luquillo'])['kind'] !== 'unknown') { $fail('no base means no estimate'); }
$luquillo = travelEstimate('san-juan', $beaches['luquillo']);
if ($luquillo['min'] < 30 || $luquillo['max'] > 80) { $fail('San Juan to Luquillo is implausible: ' . json_encode($luquillo)); }
echo 'Travel estimates agree across ' . count($cases) . " cases.\n";
