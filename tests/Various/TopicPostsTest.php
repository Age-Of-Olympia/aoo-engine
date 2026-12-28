<?php

namespace Tests\Various;

use App\ReadModel\TopicPosts;
use App\Service\PlayerService;
use Classes\Json;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** Who reads what of a topic: the moderation's hidden posts, those awaiting approval, and what each reader may do. */
#[Group('database')]
class TopicPostsTest extends LegacyPlayerFixtureTestCase
{
    private const POSTS_DIR = __DIR__ . '/../../datas/private/forum/posts/';

    /** @var list<string> files written by the case, removed in tearDown */
    private array $files = [];

    /** @var array<string, mixed> */
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
        $_SESSION = $this->session;
        parent::tearDown();
    }

    /** @param array<string, mixed> $more */
    private function post(int $name, int $author, string $text, array $more = []): object
    {
        $file = self::POSTS_DIR . $name . '.json';
        file_put_contents($file, Json::encode(['name' => $name, 'author' => $author, 'text' => $text] + $more));
        $this->files[] = $file;

        return (object) ['name' => $name];
    }

    public function testAReaderSeesNeitherHiddenPostsNorTextAwaitingApproval(): void
    {
        [$author, $reader] = [$this->createRealPlayer('GmPostAuthor'), $this->createRealPlayer('GmPostReader')];
        $_SESSION = ['playerId' => (int) $reader->id];
        $at = (int) round(microtime(true) * 1000);
        $removed = static fn (bool $hidden): array => ['deleted' => ['time' => time(), 'hidden' => $hidden]];
        $posts = [
            $this->post($at, (int) $author->id, 'premier'),
            $this->post($at + 1, (int) $author->id, 'masque', $removed(true)),
            $this->post($at + 2, (int) $author->id, 'supprime', $removed(false)),
            $this->post($at + 3, (int) $reader->id, 'le mien'),
        ];
        $read = fn (string $category, bool $moderates, bool $ownEditable = true): array => TopicPosts::posts(
            $posts,
            (object) ['name' => 'test', 'forum_id' => 'test'],
            (object) ['category_id' => $category],
            $reader,
            new PlayerService((int) $reader->id),
            $moderates,
            ownEditable: $ownEditable
        )[0];

        $seen = $read('HRP', false);
        $this->assertSame([0, 2, 3], array_keys($seen), 'the hidden one is left out');
        $this->assertStringContainsString('premier', $seen[0]['html']);
        $this->assertStringNotContainsString('supprime', $seen[2]['html']);
        $this->assertSame([[true, false], [false, true]], [[$seen[0]['gift'], $seen[0]['edit']], [$seen[3]['gift'], $seen[3]['edit']]]);
        $this->assertFalse($read('HRP', false, false)[3]['edit']);

        $moderated = $read('HRP', true);
        $this->assertStringContainsString('masque', $moderated[1]['html']);
        $this->assertSame(['restore' => 'Restaurer'], $moderated[1]['moderation']);

        $this->assertStringNotContainsString('premier', $read('RP', false)[0]['html'], 'awaiting approval');
    }
}
