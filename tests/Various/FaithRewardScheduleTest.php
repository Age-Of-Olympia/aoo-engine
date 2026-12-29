<?php

namespace Tests\Various;

use App\Service\FaithRewardDistributionService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

final class FaithRewardScheduleTest extends TestCase
{
    use LegacyBootstrapTrait;

    public function testDailyRunIsDueOnlyOnTheFirstInParisUntilDistributed(): void
    {
        $db = $this->bootstrapLegacyOrSkip('admin_settings');
        $db->beginTransaction();
        try {
            $service = new FaithRewardDistributionService();
            $key = ['name'=>'faith_last_distribution_month'];
            $db->delete('admin_settings', $key);
            foreach (['2027-01-01 00:00:00+01:00', '2028-03-01 00:00:00+01:00', '2027-07-01 00:00:00+02:00'] as $date) {
                $midnight = (new DateTimeImmutable($date))->setTimezone(new \DateTimeZone('UTC'));
                self::assertFalse($service->isDue($midnight->modify('-1 second')));
                self::assertTrue($service->isDue($midnight));
                self::assertTrue($service->isDue($midnight->modify('+3 hours')));
                self::assertTrue($service->isDue($midnight->modify('+23 hours 59 minutes 59 seconds')));
                self::assertFalse($service->isDue($midnight->modify('+1 day')));
            }
            $db->insert('admin_settings', $key + ['value'=>'2027-01']);
            $start = new DateTimeImmutable('2026-12-31 23:00:00 UTC');
            self::assertFalse($service->isDue($start));
            self::assertFalse($service->isDue($start->modify('+3 hours')));
            self::assertTrue($service->isDue($start->modify('+1 month')));
        } finally {
            $db->rollBack();
        }
    }
}
