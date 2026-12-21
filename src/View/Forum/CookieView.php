<?php

namespace App\View\Forum;
use App\Factory\PlayerFactory;
use App\Service\ForumCookieService;


class CookieView
{
    /**
     * A post's cookies: how many, who gave them (the tooltip), and why the
     * reader may not give one, null when they may.
     *
     * @return array{count: int, tooltip: string, refusal: ?string}
     */
    public static function data(object $postJson, object $player): array
    {
        $forumCookieService = new ForumCookieService();
        $givers = [];
        foreach ($forumCookieService->getAllCookiesForPost($postJson->name) as $postCookie) {
            $cookieGiver = PlayerFactory::legacy($postCookie->getPlayerId());
            $cookieGiver->get_data();
            $givers[] = $cookieGiver->data->name;
        }
        // « Cookies donnés par  A -  B », as it always read
        $tooltip = $givers === [] ? 'Pas de cookie' : substr('Cookies donnés par ' . implode('', array_map(static fn (string $name): string => ' ' . $name . ' - ', $givers)), 0, -2);
        $refusal = $forumCookieService->refusal((int) $player->id, $postJson);

        return ['count' => count($givers), 'tooltip' => $refusal !== null ? $tooltip . ' - ' . $refusal . ' ' : $tooltip, 'refusal' => $refusal];
    }

    /** @param array{count: int, tooltip: string, refusal: ?string} $cookies a post's, as data() gives them */
    public static function render(string $postName, array $cookies): void
    {
        echo '<div class="cookie-container">';
        if ($cookies['refusal'] !== null) {
            echo ' <img class="give-cookie disable"
                            src="img/ui/forum/cookie.png"
                            title="' . $cookies['refusal'] . '"
                        />';
        } else {
            echo '<img data-post-name="' . $postName . '"
                            class="give-cookie"
                            src="img/ui/forum/cookie.png"
                        />';
        }
        echo '<span class="cookie-giver" tooltip="'.$cookies['tooltip'].'" flow="right">'.$cookies['count'].'</span>';
        echo '</div>';
    }
}
