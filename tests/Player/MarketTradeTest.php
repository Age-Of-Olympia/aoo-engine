<?php

namespace Tests\Player;

use App\Exception\RefusalException;
use App\Service\BidsAsksService;
use Classes\Item;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The whole cycle of a contract: what each gesture moves, and that a refusal moves nothing. */
#[Group('items')]
class MarketTradeTest extends LegacyPlayerFixtureTestCase
{
    private Player $alice;
    private Player $bob;
    private Item $wood;
    private Item $gold;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireTableOrSkip('items_bids', 'instance_id');
        $this->alice = $this->createRealPlayer('GmAlice');
        $this->bob = $this->createRealPlayer('GmBob');
        $this->wood = $this->itemOrSkip('bois');
        $this->gold = $this->itemOrSkip('or');
        foreach ([$this->alice, $this->bob] as $player) {
            $player->get_data();
            $this->setStack($player, $this->wood, 10);
            $this->setStack($player, $this->gold, 100);
        }
    }

    protected function tearDown(): void
    {
        if ($this->link !== null) {
            foreach (['items_bids', 'items_asks'] as $table) {
                $this->link->executeStatement("DELETE FROM $table WHERE player_id IN (?, ?)", [$this->alice->id, $this->bob->id]);
            }
        }
        parent::tearDown();
    }

    public function testAnOfferIsBoughtInPartThenCancelled(): void
    {
        $market = new BidsAsksService();

        $market->Create('bids', (int) $this->wood->id, 7, 4, $this->alice);
        $this->assertHolds($this->alice, wood: 6, gold: 100);

        $offer = $this->contractOf('items_bids', $this->alice);
        $market->Accept('bids', $offer, 3, $this->bob);
        $this->assertHolds($this->bob, wood: 13, gold: 79);
        $this->assertSame(21, $this->gold->get_n($this->alice, bank: true), 'the seller is paid in the bank');

        $market->Cancel('bids', $offer, $this->alice);
        $this->assertHolds($this->alice, wood: 7, gold: 100);
        $this->assertSame(0, $this->contractOf('items_bids', $this->alice));
    }

    public function testARequestHoldsTheGoldAndPaysTheSeller(): void
    {
        $market = new BidsAsksService();

        $market->Create('asks', (int) $this->wood->id, 9, 5, $this->alice);
        $this->assertHolds($this->alice, wood: 10, gold: 55);

        $request = $this->contractOf('items_asks', $this->alice);
        $market->Accept('asks', $request, 2, $this->bob);
        $this->assertHolds($this->bob, wood: 8, gold: 118);
        $this->assertSame(2, $this->wood->get_n($this->alice, bank: true), 'the buyer is delivered in the bank');

        $market->Cancel('asks', $request, $this->alice);
        $this->assertHolds($this->alice, wood: 10, gold: 82);
    }

    public function testARefusalMovesNothing(): void
    {
        $market = new BidsAsksService();
        $market->Create('bids', (int) $this->wood->id, 60, 2, $this->alice);
        $offer = $this->contractOf('items_bids', $this->alice);

        $refusals = [
            "Pas assez d'Or." => fn () => $market->Accept('bids', $offer, 2, $this->bob),
            'Erreur de stock' => fn () => $market->Accept('bids', $offer, 3, $this->bob),
            'Quantité invalide' => fn () => $market->Accept('bids', $offer, 0, $this->bob),
            'Aucun contrat trouvé.' => fn () => $market->Cancel('bids', $offer, $this->bob),
            'Prix invalide' => fn () => $market->Create('bids', (int) $this->wood->id, 0, 1, $this->bob),
            "Vous ne possédez pas assez d'objets dans votre inventaire"
                => fn () => $market->Create('bids', (int) $this->wood->id, 5, 999, $this->bob),
        ];
        foreach ($refusals as $message => $gesture) {
            try {
                $gesture();
                $this->fail('expected: ' . $message);
            } catch (RefusalException $e) {
                $this->assertSame($message, $e->getMessage());
            }
            $this->assertHolds($this->alice, wood: 8, gold: 100);
            $this->assertHolds($this->bob, wood: 10, gold: 100);
        }
        $this->assertSame($offer, $this->contractOf('items_bids', $this->alice));
    }

    private function setStack(Player $player, Item $item, int $n): void
    {
        $item->add_item($player, $n - $item->get_n($player));
    }

    private function contractOf(string $table, Player $player): int
    {
        return (int) $this->link->fetchOne("SELECT id FROM $table WHERE player_id = ?", [$player->id]);
    }

    private function assertHolds(Player $player, int $wood, int $gold): void
    {
        $this->assertSame([$wood, $gold], [$this->wood->get_n($player), $this->gold->get_n($player)], $player->data->name);
    }
}
