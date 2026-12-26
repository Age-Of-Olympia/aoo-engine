<?php

namespace Tests\Various;

use App\Service\CultService;
use App\Service\PantheonService;
use App\Service\PantheonSettingsService;
use App\Service\RevelationAdminService as Editor;
use App\Service\RevelationService as Reader;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

final class RevelationsTest extends TestCase
{
    use LegacyBootstrapTrait;

    private const PLAYER = 908891;
    private const GOD = -908892;
    private const OTHER = -908893;
    private const ENTRY = ['title'=>'Le secret', 'body'=>"Un récit\nsur deux lignes.", 'threshold'=>7, 'display_order'=>10];

    protected function setUp(): void
    {
        $db = $this->bootstrapLegacyOrSkip('player_revelations');
        $db->beginTransaction();
        foreach ([self::PLAYER, self::GOD, self::OTHER] as $id) {
            $db->insert('players', ['id'=>$id, 'name'=>'Test'.$id, 'race'=>'nain', 'player_type'=>$id<0?'npc':'real']);
            if ($id < 0) {
                CultService::register($id);
            }
        }
        $db->insert('player_gods', ['player_id'=>self::PLAYER, 'god_id'=>self::GOD, 'affinity'=>5]);
    }

    protected function tearDown(): void
    {
        if ($this->link?->isTransactionActive()) {
            $this->link->rollBack();
        }
    }

    private function record(): int
    {
        return (int) $this->link->fetchOne('SELECT max_affinity FROM player_gods WHERE player_id=? AND god_id=?',
            [self::PLAYER, self::GOD]);
    }

    public function testPrayerUnlocksInOrderOnlyOnceEvenAfterLosingAffinity(): void
    {
        $a = Editor::save(self::GOD, 0, self::ENTRY);
        $b = Editor::save(self::GOD, 0, ['display_order'=>1, 'title'=>'La source', 'threshold'=>6] + self::ENTRY);
        self::assertSame([], Reader::read(self::PLAYER, self::GOD));
        Editor::publish(self::GOD, $a, true);
        Editor::publish(self::GOD, $b, true);
        self::assertSame([['locked'=>true, 'threshold'=>6]], Reader::read(self::PLAYER, self::GOD));
        $feedback = PantheonService::vary(self::PLAYER, self::GOD, 'prayer', false);
        self::assertStringContainsString('2 nouvelles révélations', $feedback);
        self::assertStringNotContainsString(' +2', $feedback);
        self::assertSame(7, $this->record());
        self::assertSame(['La source', 'Le secret'], array_column(Reader::read(self::PLAYER, self::GOD), 'title'));
        PantheonService::vary(self::PLAYER, self::GOD, 'destruction');
        self::assertSame(7, $this->record());
        self::assertCount(2, array_column(Reader::read(self::PLAYER, self::GOD), 'body'));
        PantheonService::vary(self::PLAYER, self::GOD, 'consecration');
        self::assertStringNotContainsString('révélation', PantheonService::vary(self::PLAYER, self::GOD, 'consecration'));
        self::assertSame(32, $this->record());
    }

    public function testOnlyTheNextPublishedThresholdFollowsNumberedStories(): void
    {
        foreach ([1=>5, 2=>100, 4=>3, 5=>7, 6=>7] as $position=>$threshold) {
            $id = Editor::save(self::GOD, 0, ['display_order'=>$position, 'threshold'=>$threshold] + self::ENTRY);
            Editor::publish(self::GOD, $id, true);
        }
        Editor::save(self::GOD, 0, ['threshold'=>6] + self::ENTRY);
        $rows = Reader::read(self::PLAYER, self::GOD);
        self::assertCount(3, $rows);
        self::assertSame([1, 4], array_column($rows, 'position'));
        self::assertSame(['locked'=>true, 'threshold'=>7], $rows[2]);

        PantheonService::vary(self::PLAYER, self::GOD, 'prayer');
        $rows = Reader::read(self::PLAYER, self::GOD);
        self::assertSame(['locked'=>true, 'threshold'=>100], $rows[4]);

        PantheonService::vary(self::PLAYER, self::GOD, 'consecration');
        PantheonService::vary(self::PLAYER, self::GOD, 'consecration');
        $complete = Reader::read(self::PLAYER, self::GOD);
        self::assertSame([1, 2, 4, 5, 6], array_column($complete, 'position'));
        self::assertNotContains(true, array_column($complete, 'locked'));
    }

    public function testPublicationLoweringThresholdAndWithdrawalRespectPastAcquisitions(): void
    {
        $id = Editor::save(self::GOD, 0, self::ENTRY);
        PantheonService::vary(self::PLAYER, self::GOD, 'prayer');
        PantheonService::vary(self::PLAYER, self::GOD, 'destruction');
        Editor::publish(self::GOD, $id, true);
        self::assertSame('Le secret', Reader::read(self::PLAYER, self::GOD)[0]['title']);
        Editor::save(self::GOD, $id, ['threshold'=>99] + self::ENTRY);
        Editor::publish(self::GOD, $id, false);
        self::assertSame('Le secret', Reader::read(self::PLAYER, self::GOD)[0]['title']);
        $this->link->insert('player_gods', ['player_id'=>self::OTHER, 'god_id'=>self::GOD, 'affinity'=>8]);
        self::assertSame([], Reader::read(self::OTHER, self::GOD));
        Editor::publish(self::GOD, $id, true);
        $locked = Reader::read(self::OTHER, self::GOD);
        self::assertSame([['locked'=>true, 'threshold'=>99]], $locked);
        Editor::save(self::GOD, $id, ['threshold'=>8] + self::ENTRY);
        self::assertSame('Le secret', Reader::read(self::OTHER, self::GOD)[0]['title']);
        self::assertSame(1, (int) $this->link->fetchOne('SELECT COUNT(*) FROM player_revelations WHERE player_id=?', [self::PLAYER]));
    }

    public function testCapReductionDoesNotEraseRecordsOrRevealUnknownGods(): void
    {
        for ($i=0; $i<6; $i++) {
            PantheonService::vary(self::PLAYER, self::GOD, 'consecration');
        }
        $id = Editor::save(self::GOD, 0, ['threshold'=>305] + self::ENTRY);
        PantheonSettingsService::save(['cap'=>250] + PantheonSettingsService::DEFAULTS, true);
        self::assertSame(305, $this->record());
        Editor::publish(self::GOD, $id, true);
        self::assertSame('Le secret', Reader::read(self::PLAYER, self::GOD)[0]['title']);
        $this->expectException(\DomainException::class);
        Reader::read(self::PLAYER, self::OTHER);
    }

    public function testDiscoveryUsesActualAffinityIncludingPriorPenalties(): void
    {
        $db = $this->link;
        $db->insert('coords', ['plan'=>'test_revelations', 'x'=>3, 'y'=>4, 'z'=>0]);
        $db->insert('players', ['id'=>908895, 'name'=>'Sanctuaire', 'player_type'=>'building',
            'race'=>'temenos', 'coords_id'=>$db->lastInsertId()]);
        $db->insert('buildings', ['player_id'=>908895]);
        CultService::configure(self::GOD, 908895, '#000000');
        $db->delete('player_gods', ['player_id'=>self::PLAYER, 'god_id'=>self::GOD]);
        PantheonService::vary(self::PLAYER, self::GOD, 'destruction');
        foreach ([-70, 0] as $threshold) {
            $id = Editor::save(self::GOD, 0, ['threshold'=>$threshold] + self::ENTRY);
            Editor::publish(self::GOD, $id, true);
        }
        self::assertStringContainsString('Une nouvelle révélation', PantheonService::discover(self::PLAYER, 908895));
        self::assertSame(-70, $this->record());
        self::assertSame(['locked'=>true, 'threshold'=>0], Reader::read(self::PLAYER, self::GOD)[1]);
        PantheonSettingsService::save(['floor'=>-20] + PantheonSettingsService::DEFAULTS, true);
        self::assertSame(-20, $this->record());
    }

    public function testRollingBackAPrayerLeavesNeitherRecordNorAcquisition(): void
    {
        $id = Editor::save(self::GOD, 0, self::ENTRY);
        Editor::publish(self::GOD, $id, true);
        $this->link->beginTransaction();
        try {
            PantheonService::vary(self::PLAYER, self::GOD, 'prayer');
            self::assertSame(7, $this->record());
            self::assertFalse(Reader::read(self::PLAYER, self::GOD)[0]['locked']);
        } finally {
            $this->link->rollBack();
        }
        self::assertSame(5, $this->record());
        self::assertSame([['locked'=>true, 'threshold'=>7]], Reader::read(self::PLAYER, self::GOD));
    }

    public function testIllustrationIsPrivateAndCanBeRemoved(): void
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $id = Editor::save(self::GOD, 0, ['image_alt'=>'Un détail'] + self::ENTRY, $png);
        Editor::publish(self::GOD, $id, true);
        self::assertSame([['locked'=>true, 'threshold'=>7]], Reader::read(self::PLAYER, self::GOD));
        self::assertFalse(Reader::illustration(self::PLAYER, $id));
        self::assertFalse(Reader::illustration(self::OTHER, $id));
        self::assertSame($png, Editor::illustration(self::GOD, $id)['illustration']);
        PantheonService::vary(self::PLAYER, self::GOD, 'prayer');
        $row = Reader::read(self::PLAYER, self::GOD)[0];
        self::assertSame($id, $row['image']);
        self::assertSame('Un détail', $row['alt']);
        self::assertSame($png, Reader::illustration(self::PLAYER, $id)['illustration']);
        Editor::publish(self::GOD, $id, false);
        self::assertSame('image/png', Reader::illustration(self::PLAYER, $id)['image_mime']);
        Editor::save(self::GOD, $id, ['remove_image'=>1] + self::ENTRY);
        self::assertFalse(Reader::illustration(self::PLAYER, $id));
        self::assertArrayNotHasKey('image', Reader::read(self::PLAYER, self::GOD)[0]);
    }

    public function testInvalidImageAndThresholdAreRejected(): void
    {
        foreach ([[['image_alt'=>'Image'], '<svg/>'], [['threshold'=>1001], null], [['threshold'=>''], null],
            [['image_alt'=>'Image'], str_repeat('a', Editor::MAX_BYTES+1)]] as [$input, $bytes]) {
            try {
                Editor::save(self::GOD, 0, $input + self::ENTRY, $bytes);
                self::fail('Enregistrement invalide accepté.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame([], Editor::catalogue(self::GOD));
            }
        }
    }
}
