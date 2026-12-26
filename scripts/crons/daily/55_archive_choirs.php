<?php
$total=0;
do {
    $count=\App\Service\ChoirService::archive();
    $total+=$count;
} while ($count===250);
echo $total.' messages de Chœur archivés';
