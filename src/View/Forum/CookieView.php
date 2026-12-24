<?php

namespace App\View\Forum;


class CookieView
{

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
