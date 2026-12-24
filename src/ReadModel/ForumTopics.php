<?php

namespace App\ReadModel;

use App\Service\PlayerService;
use Classes\Db;
use Classes\Forum;

/** A forum's topics, as rows. */
final class ForumTopics
{
    /**
     * A forum's topics as rows, the pinned ones first, then by their last
     * post, newest first: title, author, how many posts, whether one has
     * read them all, the link to the first post not read (or the last),
     * and who wrote last and when. The missives are the reader's own.
     * `search`: only the topics whose title or a post holds it.
     *
     * @return list<array{id: string, title: string, unread: bool, pinned: bool, waiting: bool, author: string, posts: int,
     *     nextLink: string, lastLink: string, lastAuthor: string, lastDate: string, lastTime: string}>
     */
    public static function rows(object $player, object $forumJson, PlayerService $players, ?string $search = null): array
    {
        $topics = $forumJson->topics;
        $views = [];
        if ($forumJson->name == 'Missives') {
            [$topics, $views] = self::missives((int) $player->id);
        }
        $pinned = [];
        $others = [];
        foreach ($topics as $top) {
            $topJson = json()->decode('forum', 'topics/' . $top->name);
            if (!$topJson || ($search !== null && !self::matches($topJson, $search))) {
                continue;
            }
            $row = self::row($player, $forumJson, $topJson, (string) $top->name, $views[$top->name] ?? Forum::get_views($topJson), $players);
            $at = timestampNormalization($topJson->last->time);
            empty($topJson->pined) ? $others[] = [$at, $row] : $pinned[] = [$at, $row];
        }
        // Newest first; topics last written in the same second all stay
        $sorted = static function (array $rows): array {
            usort($rows, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

            return array_column($rows, 1);
        };

        return [...$sorted($pinned), ...$sorted($others)];
    }

    /**
     * The reader's missives and when they read each, as the forum's topic
     * list and views read them.
     *
     * @return array{0: list<object>, 1: array<string, object>}
     */
    private static function missives(int $playerId): array
    {
        $topics = [];
        $views = [];
        $res = (new Db())->exe('SELECT name, viewed, last_post FROM players_forum_missives WHERE player_id = ?', $playerId);
        while ($row = $res->fetch_object()) {
            $topics[] = (object) ['name' => $row->name];
            // Read before last_post was kept: the whole missive counts as read
            $views[$row->name] = (object) [$playerId => ($row->viewed && $row->last_post == 0) ? -1 : $row->last_post];
        }

        return [$topics, $views];
    }

    private static function matches(object $topJson, string $search): bool
    {
        return strpos(strtolower($topJson->title), strtolower($search)) !== false || self::postsContain($topJson->posts, $search);
    }

    /**
     * @return array{id: string, title: string, unread: bool, pinned: bool, waiting: bool, author: string, posts: int,
     *     nextLink: string, lastLink: string, lastAuthor: string, lastDate: string, lastTime: string}
     */
    private static function row(object $player, object $forumJson, object $topJson, string $id, mixed $views, PlayerService $players): array
    {
        $postTotal = count($topJson->posts);
        $lastPost = $topJson->last->time;
        $lastRead = self::lastReadPost((int) $player->id, (int) $lastPost, $views);
        $unread = $lastRead < $lastPost;
        $nextLink = '';
        if ($unread && $lastRead > 0) {
            $next = self::nextPost($lastRead, $topJson);
            $nextLink = "&page={$next['page']}#{$next['post']}";
        }
        $author = $players->GetPlayer($topJson->author);
        $author->get_data(false);
        $lastAuthor = $players->GetPlayer($topJson->last->author);
        $lastAuthor->get_data(false);
        $at = timestampNormalization($topJson->last->time);
        $date = date('d/m/Y', $at);
        $date = match ($date) {
            date('d/m/Y', time()) => 'Aujourd\'hui',
            date('d/m/Y', time() - 86400) => 'Hier',
            default => $date,
        };

        return [
            'id' => $id,
            'title' => (string) $topJson->title,
            'unread' => $unread,
            'pinned' => !empty($topJson->pined),
            'waiting' => $forumJson->category_id == 'RP' && !isset($topJson->approved),
            'author' => (string) $author->data->name,
            'posts' => $postTotal,
            'nextLink' => $nextLink,
            'lastLink' => '&page=' . Forum::get_pages($postTotal) . '#' . $lastPost,
            'lastAuthor' => (string) $lastAuthor->data->name,
            'lastDate' => $date,
            'lastTime' => date('H:i', $at),
        ];
    }

    /** The last post that player read: the whole topic for an animator's character that never opened it, -1 for a player who never did. */
    public static function lastReadPost(int $playerId, int $lastPost, mixed $views): int
    {
        if(is_array($views) && array_is_list($views))
        {
            return in_array($playerId, $views) ? $lastPost : -1;
        }
        else
        {
            if(isset($views->$playerId))
            {
               return $views->$playerId < 0 ? $lastPost : $views->$playerId;
            }
            return -1;
        }
    }

    /** @return array{post: int|string, page: int} the post after that one, the first when it is gone */
    public static function nextPost(int $postId, object $data): array
    {
        $posts = $data->posts;
        $index = array_search($postId, array_column($posts, 'name'));
        if ($index === false) {
            $index= 0; // Post not found, return first page as default
        } elseif(isset($posts[$index+1]))
        {
           $index++;
        }
        $nextPostId= $posts[$index]->name;
        return array('post'=>$nextPostId, 'page'=> (int)floor(($index) / Forum::$PostsPerPage) + 1);
    }

    /** @param array<object> $posts */
    public static function postsContain(array $posts, string $search): bool
    {
        $search = strtolower($search);
        foreach ($posts as $post) {
            $postJson = json()->decode('forum', 'posts/' . $post->name);
            if (empty($postJson->deleted) && strpos(strtolower($postJson->text), $search) !== false) {
                return true;
            }
        }
        return false;
    }
}
