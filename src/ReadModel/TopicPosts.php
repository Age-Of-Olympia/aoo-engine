<?php

namespace App\ReadModel;

use App\ReadModel\Matricule;
use App\Service\FactionService;
use App\Service\PlayerService;
use App\Service\RaceService;
use App\Service\ReputationService;
use App\Service\ReputationSettingsService;
use Classes\Forum;
use Classes\bbcode;

/** A topic's posts, page by page. */
final class TopicPosts
{
    /**
     * The page asked of a topic (the first when none), how many pages it
     * has, and the index of the page's first post; null for a page it
     * does not have.
     *
     * @return ?array{0: int, 1: int, 2: int}
     */
    public static function paging(object $topJson, mixed $asked): ?array
    {
        $pages = Forum::get_pages(count($topJson->posts));
        if (empty($asked)) {
            return [1, $pages, 0];
        }
        if (!is_numeric($asked) || $asked < 1 || $asked > $pages) {
            return null;
        }

        return [(int) $asked, $pages, ((int) $asked - 1) * Forum::$PostsPerPage];
    }

    /**
     * The posts as data, keyed by their index in the topic, and the name of
     * the last one looked at (what the reader has now seen). A post hidden
     * by the moderation is left out for whoever may not moderate. Read-only
     * (under a reply) drops the gift, edit, moderation and cookies.
     *
     * @param bool $ownEditable whether readers may edit their own posts from here
     * @param array<int, object> $posts post refs keyed by their index in the topic
     * @return array{0: array<int, array<string, mixed>>, 1: int|string}
     */
    public static function posts(
        array $posts,
        object $topJson,
        object $forumJson,
        \Classes\Player $player,
        PlayerService $playerService,
        bool $canModerate,
        bool $readOnly = false,
        bool $ownEditable = true
    ): array {
        $services = [new RaceService(), new FactionService(), new ReputationService()];
        $cookies = !$readOnly && ($topJson->forum_id != 'Missives' || (new ReputationSettingsService())->missiveCookies());
        $rows = [];
        $last = 0;
        foreach ($posts as $postN => $post) {
            $postJson = json()->decode('forum', 'posts/' . $post->name);
            $last = $postJson->name;
            if (!$canModerate && !empty($postJson->deleted->hidden)) {
                continue;
            }
            $rows[$postN] = self::post($postN, $postJson, $topJson, $forumJson, $player, $playerService, $canModerate, $readOnly, $ownEditable, $services)
                + ['cookies' => $cookies ? PostCookies::of($postJson, $player) : null];
        }

        return [$rows, $last];
    }

    /**
     * @param array{0: RaceService, 1: FactionService, 2: ReputationService} $services
     * @return array<string, mixed>
     */
    private static function post(int $postN, object $postJson, object $topJson, object $forumJson, \Classes\Player $player, PlayerService $playerService, bool $canModerate, bool $readOnly, bool $ownEditable, array $services): array
    {
        [$races, $factions, $reputation] = $services;
        $author = $playerService->GetPlayer($postJson->author);
        $author->get_data(false);
        // A faction's own forum shows the author's secret faction, when it is one of its factions
        $secret = isset($forumJson->factions) && in_array($author->data->secretFaction, $forumJson->factions);
        $factionId = $secret ? $author->data->secretFaction : $author->data->faction;
        $factionJson = $factions->getFactionData($factionId);
        $at = timestampNormalization($postJson->name);
        $date = date('d/m/Y', $at);
        $date = match ($date) {
            date('d/m/Y', time()) => 'Aujourd\'hui',
            date('d/m/Y', time() - 86400) => 'Hier',
            default => $date,
        };
        $text = $postJson->text;
        if ($forumJson->category_id == 'RP' && !isset($topJson->approved) && !\App\Service\AdminAuthorizationService::isAdmin()) {
            $text = '[i]Texte dans une langue qui vous est inconnue.[/i]

                        hrp: ce texte est en attente de l\'approbation d\'un modérateur.';
        }
        if (!empty($postJson->deleted)) {
            $text = $canModerate
                ? "[i]" . (empty($postJson->deleted->hidden) ? 'Supprimé' : 'Masqué') . " par la modération le " . date('d/m/Y H:i', $postJson->deleted->time) . " :[/i]\n\n" . $text
                : '[i]Message supprimé par la modération.[/i]';
        }
        $rewards = [];
        foreach ($postJson->rewards ?? [] as $reward) {
            $giver = $playerService->GetPlayer($reward->player_id);
            $giver->get_data(false);
            $rewards[] = ['image' => (string) $reward->img, 'title' => $giver->data->name . ' (' . $reward->pr . 'Pr)'];
        }
        $own = $postJson->author == $_SESSION['playerId'];

        return [
            'name' => (string) $postJson->name,
            'number' => $postN + 1,
            'page' => intdiv($postN, Forum::$PostsPerPage) + 1,
            'author' => [
                'id' => (int) $author->id,
                'name' => (string) $author->data->name,
                'mini' => (string) $author->data->mini,
                'matricule' => Matricule::label($author),
                'race' => (string) $races->getRaceData($author->data->race)->name,
                'npc' => $author->id < 0,
                'reputation' => $reputation->title(ReputationService::fromStored((int) $author->data->pr)),
                'rank' => (int) $author->data->rank,
                'faction' => [
                    'id' => (string) $factionId,
                    'name' => (string) $factionJson->name,
                    'icon' => (string) $factionJson->raFont,
                    'role' => (string) $factionJson->role[$secret ? $author->data->secretFactionRole : $author->data->factionRole]->name,
                ],
            ],
            'date' => $date,
            'time' => date('H:i', $at),
            'deleted' => !empty($postJson->deleted),
            'html' => '<div style="padding: 10px;">' . (new bbcode())->render(htmlentities($text)) . '</div>',
            'rewards' => $rewards,
            // What the reader may do: give a reward to another's post, edit their own (or anyone's, as super admin), moderate
            'gift' => !$readOnly && !$own,
            'edit' => !$readOnly && ($own ? $ownEditable : \App\Service\AdminAuthorizationService::isSuperAdmin()),
            'moderation' => $canModerate && !$readOnly
                ? (empty($postJson->deleted) ? ['delete' => 'Supprimer', 'hide' => 'Masquer'] : ['restore' => 'Restaurer'])
                : [],
        ];
    }
}
