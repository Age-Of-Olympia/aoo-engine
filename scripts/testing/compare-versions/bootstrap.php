<?php

/**
 * Loads the game of a throwaway copy (its folder is the first argument), and
 * refuses any other database: the scripts that include this one rewrite
 * characters at will.
 */

declare(strict_types=1);

// Deployed with scripts/: never from a browser.
if (PHP_SAPI !== 'cli') {
    exit;
}

chdir($argv[1]);
$_SERVER['DOCUMENT_ROOT'] = $argv[1];
define('NO_LOGIN', true);
require $argv[1] . '/config.php';

$db = App\Factory\EntityManagerFactory::getEntityManager()->getConnection();
if ($db->fetchOne('SELECT DATABASE()') !== 'aoo4_throwaway') {
    fwrite(STDERR, "Not a throwaway copy: start one with throwaway-copy.sh\n");
    exit(1);
}
