<?php

namespace Tests\Various;

use App\Service\PlanJsonValidator;
use PHPUnit\Framework\TestCase;

/** The game skips a missing background: only the admin can tell. */
class PlanJsonValidatorImagesTest extends TestCase
{
    /** Any file of the repository will do, game images are not in git. */
    private const EXISTING = 'css/shikashi-icons/sun.png';

    public function testAMissingBackgroundIsReported(): void
    {
        $warnings = $this->warnings(['bg' => 'img/tiles/<absent>.png']);

        self::assertSame([
            'Image de fond introuvable : <code>img/tiles/&lt;absent&gt;.png</code>',
        ], $warnings);
    }

    public function testAnExistingOrUnsetBackgroundIsFine(): void
    {
        self::assertSame([], $this->warnings(['bg' => self::EXISTING]));
        self::assertSame([], $this->warnings(['bg' => '']));
        self::assertSame([], $this->warnings([]));
    }

    /**
     * @param array<string, ?string> $plan
     * @return string[]
     */
    private function warnings(array $plan): array
    {
        return PlanJsonValidator::validate((object) $plan, 'plan_test')['warnings'];
    }
}
