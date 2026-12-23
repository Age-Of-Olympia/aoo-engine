<?php
/* An animated image cut into a strip of still frames, for the animated
 * layers of the new board (App\Board\AnimatedStrip). Versioned by the
 * image's mtime in the URL, so the browser keeps it. No session: it is the
 * same for everyone. */

require_once __DIR__ . '/vendor/autoload.php';
chdir(__DIR__);

$img = (string) ($_GET['img'] ?? '');
// No dot outside the extension: nothing above img/
$strip = preg_match('#^img/[\w/-]+\.(gif|webp|png)$#', $img) === 1 ? \App\Board\AnimatedStrip::file($img) : null;

if ($strip === null) {
    http_response_code(404);
    exit();
}

header('Content-Type: image/webp');
header('Cache-Control: public, max-age=31536000, immutable');
readfile($strip);
