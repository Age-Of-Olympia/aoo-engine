<?php

namespace App\View\Forum;
use App\Factory\PlayerFactory;
use App\Service\ForumCookieService;


class CookieView
{
    public static function displayCookieView($postJson,$player): void
    {
        echo '<div class="cookie-container">';
        $forumCookieService = new ForumCookieService();
        $tooltip  = " ";
        $nbCookie = 0;
        $allPostCookies = $forumCookieService->getAllCookiesForPost($postJson->name);
        if (!empty($allPostCookies)){
            $tooltip  = "Cookies donnés par ";
            foreach($allPostCookies as $postCookie){
                $cookieGiver = PlayerFactory::legacy($postCookie->getPlayerId());
                $cookieGiver->get_data();
                $tooltip.=' '. $cookieGiver->data->name. ' - ';
                $nbCookie ++;
            }
            $tooltip = substr($tooltip, 0, -2); //remove unwanted trailing - 
        }else{
            $tooltip  = "Pas de cookie";
        }
        $refusal = $forumCookieService->refusal((int) $player->id, $postJson);
        if ($refusal !== null) {
            echo ' <img class="give-cookie disable"
                            src="img/ui/forum/cookie.png"
                            title="' . $refusal . '"
                        />';
            $tooltip .= ' - ' . $refusal . ' ';
        } else {
            echo '<img data-post-name="' . $postJson->name . '"
                            class="give-cookie"
                            src="img/ui/forum/cookie.png"
                        />';
        }
        echo '<span class="cookie-giver" tooltip="'.$tooltip.'" flow="right">'.$nbCookie.'</span>';
        echo '</div>';
    }
}
