<?php
if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__).'/config/bootstrap.php';
$db = App\Factory\EntityManagerFactory::getEntityManager()->getConnection();
if (!$db->createSchemaManager()->tablesExist(['cults'])) {
    fwrite(STDERR, "Le catalogue des cultes doit être installé avant ce contrôle.\n");
    exit(1);
}
echo 'Cultes : '.$db->fetchOne('SELECT COUNT(*) FROM cults').PHP_EOL;
foreach ($db->fetchAllAssociative("SELECT p.id,p.player_type,p.godId FROM players p
    LEFT JOIN cults c ON c.god_id=p.godId
    WHERE p.godId<>0 AND c.god_id IS NULL") as $row) {
    echo 'Affiliation à examiner : '.json_encode($row).PHP_EOL;
}
echo 'PF : '.$db->fetchOne('SELECT SUM(pf) FROM players').PHP_EOL;
