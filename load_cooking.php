<?php

require_once('config.php');

if (empty($_GET['targetId'])) {
    exit('error cooking');
}

include('scripts/cooking/body.php');
