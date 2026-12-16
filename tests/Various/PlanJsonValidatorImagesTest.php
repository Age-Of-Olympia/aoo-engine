<?php

namespace Tests\Various;

use App\Service\PlanJsonValidator;
use PHPUnit\Framework\TestCase;

/** The game skips a missing background or mask: only the admin can tell. */
class PlanJsonValidatorImagesTest extends TestCase
{
    /** Any file of the repository will do, game images are not in git. */
    private const EXISTING = 'css/shikashi-icons/sun.png';

    public function testMissingImagesAreReported(): void
    {
        $warnings = $this->warnings(['bg' => 'img/tiles/<absent>.png', 'mask' => 'img/tiles/absent.webp']);

        self::assertSame([
            'Image de fond introuvable : <code>img/tiles/&lt;absent&gt;.png</code>',
            'Masque introuvable : <code>img/tiles/absent.webp</code>',
        ], $warnings);
    }

    public function testExistingOrUnsetImagesAreFine(): void
    {
        self::assertSame([], $this->warnings(['bg' => self::EXISTING, 'mask' => null]));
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
