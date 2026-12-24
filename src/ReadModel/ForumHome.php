<?php

namespace App\ReadModel;

use Classes\Forum;

/** The forums by category, with what the player has not read. */
final class ForumHome
{
    /**
     * The forums by category, as the home shows them: the unread topics
     * of each forum, summed on its category, and how many topics it has.
     * A private forum one may not enter is left out.
     *
     * @return list<array{name: string, unread: int, forums: list<array{name: string, image: string, unread: int, topics: int}>}>
     */
    public static function of(object $player): array
    {
        $unreadByForum = (new \App\Service\ForumService())->GetUnreadCountByForum($player);
        $categories = [];
        foreach (['RP', 'Privés', 'HRP'] as $cat) {
            $catJson = json()->decode('forum', 'categories/' . $cat);
            $unread = 0;
            foreach ($catJson->forums as $forum) {
                $unread += $unreadByForum[$forum->name] ?? 0;
            }
            $forums = [];
            foreach ($catJson->forums as $forum) {
                $forJson = json()->decode('forum', 'forums/' . $forum->name);
                $private = $catJson->name == 'Privés';
                if ($private && !Forum::may_access($player, $forJson)) {
                    continue;
                }
                $forums[] = [
                    'name' => (string) $forJson->name,
                    'image' => 'img/ui/forum/' . ($private ? 'Privés' : $forJson->name) . '.webp',
                    'unread' => (int) ($unreadByForum[$forJson->name] ?? 0),
                    'topics' => count($forJson->topics),
                ];
            }
            $categories[] = ['name' => (string) $catJson->name, 'unread' => $unread, 'forums' => $forums];
        }

        return $categories;
    }
}
