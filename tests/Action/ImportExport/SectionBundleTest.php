<?php

namespace Tests\Action\ImportExport;

use App\Factory\EntityManagerFactory;
use App\Interface\ObjectExporterInterface;
use App\Interface\ObjectImporterInterface;
use App\Service\ImportExport\BundleEnvelope;
use App\Service\ImportExport\CookingExporter;
use App\Service\ImportExport\CookingImporter;
use App\Service\ImportExport\MonsterExporter;
use App\Service\ImportExport\MonsterImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\BundleFixtures;

#[Group('import-export')]
class SectionBundleTest extends TestCase
{
    protected function setUp(): void
    {
        try {
            require_once __DIR__ . '/../../../config/bootstrap.php';
            EntityManagerFactory::getEntityManager()->getConnection()->fetchOne('SELECT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        BundleFixtures::load('monsters', 'cooking');
    }

    /** @return array<string, array{0: ObjectExporterInterface, 1: ObjectImporterInterface, 2: string, 3: string, 4: string}> section, column and setting to change */
    public static function bundles(): array
    {
        return [
            'cooking' => [new CookingExporter(), new CookingImporter(), 'cooking_ingredient_kinds', 'label', 'cooking_max_ingredients'],
            'monsters' => [new MonsterExporter(), new MonsterImporter(), 'monster_tempers', 'label', 'monster_stroll'],
        ];
    }

    #[DataProvider('bundles')]
    public function testABundleComesBackAsItLeft(ObjectExporterInterface $exporter, ObjectImporterInterface $importer, string $section, string $column, string $setting): void
    {
        $before = $exporter->exportAll();
        $this->assertStringNotContainsString('_id"', BundleEnvelope::encode(BundleEnvelope::build($exporter->objectType(), $before)));

        $same = $importer->import(self::travel($exporter, $before));
        $this->assertSame([[], [], [], []], [$same->created(), $same->updated(), $same->rejected(), $same->warnings()]);
        $this->assertSame($before, $exporter->exportAll());

        $changed = $before;
        foreach ($changed as &$part) {
            if ($part['name'] === $section) {
                $part['lines'][0][$column] = 'Changé';
            } elseif (isset($part['values'])) {
                $part['values'][$setting]++;
            }
        }
        unset($part);
        $this->assertCount(2, $importer->preview(self::travel($exporter, $changed))->updated());
        $this->assertSame($before, $exporter->exportAll(), 'The preview must not write.');
        try {
            $this->assertCount(2, $importer->import(self::travel($exporter, $changed))->updated());
            $this->assertSame($changed, $exporter->exportAll());
        } finally {
            $importer->import($before);
        }
        $this->assertSame($before, $exporter->exportAll());
    }

    public function testListsThatDoNotHoldTogetherAreRefusedInThePreview(): void
    {
        $before = [(new CookingExporter())->exportAll(), (new MonsterExporter())->exportAll()];

        $flavours = (new CookingImporter())->preview([['name' => 'cooking_flavours', 'lines' => []]]);
        $this->assertStringContainsString('Une liste utilise des codes qui n\'existent pas', $flavours->rejected()[0]['reason']);
        $this->assertNotSame([], $flavours->warnings(), 'The lines that would go are listed.');

        $monsters = new MonsterImporter();
        $temper = ['code' => 'autre', 'label' => 'Autre', 'hint' => '', 'attacks_from' => 1, 'flees_under' => 1, 'hesitation' => 100, 'dying_under' => 1, 'frightening' => 0];
        $this->assertStringContainsString('encore le tempérament', $monsters->preview([['name' => 'monster_tempers', 'lines' => [$temper]]])->rejected()[0]['reason']);
        $this->assertStringContainsString('Race inconnue', $monsters->preview([['name' => 'monster_types', 'lines' => [['name' => 'licorne_test']]]])->rejected()[0]['reason']);
        $this->assertTrue($monsters->preview([['name' => 'players', 'lines' => []]])->hasRejections());
        $this->assertTrue($monsters->preview([['name' => 'monster_types', 'lines' => ['x']]])->hasRejections());

        $this->assertSame($before, [(new CookingExporter())->exportAll(), (new MonsterExporter())->exportAll()]);
    }

    /** All the types may move to new tempers in the bundle that removes the old ones. */
    public function testTypesAndTempersChangeTogether(): void
    {
        $sections = array_column((new MonsterExporter())->exportAll(), null, 'name');
        foreach ($sections['monster_tempers']['lines'] as &$temper) {
            $temper['code'] = 'x_' . substr((string) $temper['code'], 0, 12);
        }
        foreach ($sections['monster_types']['lines'] as &$type) {
            $type['temper'] = 'x_' . substr((string) $type['temper'], 0, 12);
        }
        unset($temper, $type);

        $this->assertSame([], (new MonsterImporter())->preview(array_values($sections))->rejected());
    }

    /**
     * @param array<int, array<string, mixed>> $objects
     * @return array<int, mixed>
     */
    private static function travel(ObjectExporterInterface $exporter, array $objects): array
    {
        return BundleEnvelope::parse(BundleEnvelope::encode(BundleEnvelope::build($exporter->objectType(), $objects)))->objects;
    }
}
