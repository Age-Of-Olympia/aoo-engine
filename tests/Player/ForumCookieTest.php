<?php

namespace Tests\Player;

use App\Service\ForumCookieService;
use Classes\Player;
use InvalidArgumentException;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The server applies the rules the page shows: a cookie earns reputation. */
class ForumCookieTest extends LegacyPlayerFixtureTestCase
{
    private const TOPIC = ['name' => 1, 'forum_id' => 'Test'];

    private Player $author;
    private Player $reader;
    private string $postName;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = $this->createRealPlayer('CookieAuthor');
        $this->reader = $this->createRealPlayer('CookieReader');
        $this->postName = (string) (int) round(microtime(true) * 1000);
    }

    protected function tearDown(): void
    {
        $this->link?->executeStatement('DELETE FROM forums_cookie WHERE player_id IN (?, ?)', [$this->author->id, $this->reader->id]);
        parent::tearDown();
    }

    private function post(?string $name = null): object
    {
        return (object) ['name' => $name ?? $this->postName, 'author' => $this->author->id];
    }

    private function reputation(): int
    {
        return (int) $this->link->fetchOne('SELECT pr FROM players WHERE id = ?', [$this->author->id]);
    }

    public function testACookieEarnsReputationOnce(): void
    {
        $before = $this->reputation();
        $service = new ForumCookieService();

        $service->giveCookie($this->reader, $this->post(), (object) self::TOPIC);
        $after = $this->reputation();
        $this->assertGreaterThan($before, $after);

        try {
            $service->giveCookie($this->reader, $this->post(), (object) self::TOPIC);
            $this->fail('A second cookie must be refused');
        } catch (InvalidArgumentException) {
            $this->assertSame($after, $this->reputation());
        }
    }

    public function testNoCookieForOneself(): void
    {
        $this->expectExceptionMessage('auteur');
        (new ForumCookieService())->giveCookie($this->author, $this->post(), (object) self::TOPIC);
    }

    public function testNoCookieForAnOldPost(): void
    {
        $this->expectExceptionMessage('Trop tard');
        (new ForumCookieService())->giveCookie($this->reader, $this->post('1000000000000'), (object) self::TOPIC);
    }
}
