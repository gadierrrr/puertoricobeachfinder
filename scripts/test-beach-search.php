#!/usr/bin/env php
<?php
/** Beach searches ignore accents; menu search also matches alternate names. */
require_once __DIR__ . '/../bootstrap.php';
require_once APP_ROOT . '/inc/db.php';
if (appEnv() !== 'dev') throw new RuntimeException('Use a disposable development database.');
$_SERVER['DOCUMENT_ROOT'] = PUBLIC_ROOT;

$db = getDb();
$db->exec('BEGIN');
try {
    execute('INSERT INTO beaches(id,slug,name,municipality,lat,lng,cover_image,publish_status)
        VALUES("search-fixture","search-fixture","Peñón Zárragüa","Añasco",0,0,"/images/placeholder-beach.jpg","published")');
    execute('INSERT INTO beach_aliases(beach_id,alias) VALUES("search-fixture","La Poza Ficticia")');
    $source = file_get_contents(PUBLIC_ROOT . '/api/beach-search.php');
    preg_match('/\$rows = query\(\s*"(.*?)",/s', $source, $match) || throw new RuntimeException('Menu search query not found');
    $sql = stripcslashes($match[1]);
    foreach (['Penon Zarragua' => 1, 'peñón zárragüa' => 1, 'poza ficticia' => 1, 'no such beach zz' => 0] as $term => $expected) {
        $rows = query($sql, [':q' => "%$term%", ':qstart' => "$term%"]);
        if ($rows === false || count($rows) !== $expected) throw new RuntimeException("Menu search failed for '$term'");
    }
    foreach (['inc/collection_query.php', 'public/api/beaches-map.php', 'public/api/beaches.php', 'public/index.php'] as $file) {
        $code = file_get_contents(APP_ROOT . '/' . $file);
        if (preg_match('/b\.(name|municipality|description) LIKE :search/', $code)) throw new RuntimeException("Accent-sensitive search in $file");
    }
    $row = queryOne('SELECT COUNT(*) AS n FROM beaches b WHERE fold_accents(b.municipality) LIKE fold_accents(:t) AND b.id = "search-fixture"', [':t' => '%ANASCO%']);
    if ((int) $row['n'] !== 1) throw new RuntimeException('Accent folding failed');
    echo "Beach search accent and alternate-name checks pass.\n";
} finally {
    $db->exec('ROLLBACK');
}
