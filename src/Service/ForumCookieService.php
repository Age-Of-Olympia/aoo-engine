<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use App\Entity\ForumCookie;
use Classes\Player;
use InvalidArgumentException;

class ForumCookieService
{
    private const SECONDS_PER_DAY = 86400;

    private $entityManager;

    public function __construct()
    {
        // Fetch the entity manager from your custom factory
        $this->entityManager = EntityManagerFactory::getEntityManager();
    }

    public function getForumCookie(int $playerId, String $postName): array
    {
        $repo = $this->entityManager->getRepository(ForumCookie::class);

        return $repo->findBy(['player_id' => $playerId, 'post_name'=>$postName]);
    }

    public function getAllCookiesForPost(String $postName): array
    {
        $repo = $this->entityManager->getRepository(ForumCookie::class);

        return $repo->findBy(['post_name'=>$postName]);
    }

    public function create(int $playerId, String $postName ) : void
    {
        $forumCookie = new ForumCookie();
        $forumCookie->setPostName($postName);
        $forumCookie->setPlayerId($playerId);

        $this->entityManager->persist($forumCookie);
        $this->entityManager->flush();
    }

    /** Why this player may not give a cookie to this post, null when they may. The page and the server both ask here. */
    public function refusal(int $playerId, object $postJson): ?string
    {
        if (!empty($this->getForumCookie($playerId, $postJson->name))) {
            return 'Vous avez donné un cookie';
        }
        if ($playerId === (int) $postJson->author) {
            return 'Vous êtes l\'auteur du message';
        }

        // A post is named after its date, in milliseconds
        $maxAge = (new ReputationSettingsService())->cookieMaxDays() * self::SECONDS_PER_DAY;

        return $postJson->name / 1000 < time() - $maxAge ? 'Trop tard pour donner un cookie' : null;
    }

    /** The caller has checked that the player can read the topic. */
    public function giveCookie(Player $player, object $postJson, object $topJson): void
    {
        $isMissive = $topJson->forum_id == 'Missives';
        $refusal = $isMissive && !(new ReputationSettingsService())->missiveCookies()
            ? 'Impossible de donner un cookie sur une missive'
            : $this->refusal((int) $player->id, $postJson);
        if ($refusal !== null) {
            throw new InvalidArgumentException($refusal);
        }

        // First: its primary key stops a second, simultaneous cookie before it earns anything
        $this->create((int) $player->id, (string) $postJson->name);

        if (!$isMissive) {
            $author = new Player($postJson->author);
            $reputation = new ReputationService();
            $reputation->add((int) $author->id, $reputation->perCookie($author->check_share_factions($player)));
        }
    }

}
