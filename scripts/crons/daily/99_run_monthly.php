<?php

use App\Service\CronService;
use App\Service\FaithRewardDistributionService;

if ((new FaithRewardDistributionService())->isDue(new DateTimeImmutable())) {
    (new CronService())->executeCron('monthly');
}
