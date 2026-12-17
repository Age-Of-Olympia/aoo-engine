<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rewrites the base tutorial in plain French, true on a phone as on a
 * computer, and points the attack result at the target's whole card: the
 * wound veil alone is a thin strip at the bottom of the portrait.
 */
final class Version20261217120000_ClearerTutorialTexts extends AbstractMigration
{
    /** @var array<string, array{string, string}> step => [title, text] */
    private const TEXTS = [
        'welcome' => [
            'Bienvenue !',
            'Bienvenue dans Age of Olympia ! Ce tutoriel vous apprend les bases du jeu : vous déplacer, récolter des ressources et combattre. Laissez-vous guider !',
        ],
        'your_character' => [
            'Votre personnage',
            "Voici <strong>votre personnage</strong>, au centre du damier. C'est lui que vous incarnez dans le monde d'Olympia.",
        ],
        'meet_gaia' => [
            'Gaïa, votre guide',
            'Voici <strong>Gaïa</strong>, la déesse de la Terre. Elle fait et défait le monde, et elle veille sur vous pendant ce tutoriel. <strong>Cliquez sur elle</strong> pour voir sa fiche.',
        ],
        'close_card' => [
            'Regarder une autre case',
            "La <strong>fiche</strong> de Gaïa s'affiche sous le damier. Quand vous cliquez sur une autre case, vous voyez ce qu'elle contient. Essayez : <strong>cliquez sur la case en surbrillance</strong>.",
        ],
        'movement_intro' => [
            'Se déplacer',
            "Vous pouvez aller sur les <strong>cases</strong> qui vous entourent, sauf sur celles marquées d'un <strong>⛔</strong> : un mur, un personnage ou un obstacle les occupe. En jeu, vous pourrez afficher ces repères avec le bouton <strong>Affichage</strong> du damier, ou dans vos options.",
        ],
        'first_move' => [
            'Premier pas',
            '<strong>Cliquez sur une case en surbrillance</strong>, puis cliquez une seconde fois dessus pour y aller.',
        ],
        'movement_limit_warning' => [
            'Des mouvements limités',
            'Vous avez <strong>{max_mvt} mouvements</strong> par tour. Votre premier pas était gratuit, mais <strong>à partir de maintenant, chaque déplacement coûte 1 mouvement</strong>.',
        ],
        'show_characteristics' => [
            'Vos caractéristiques',
            "Vos caractéristiques s'affichent <strong>en haut de l'écran</strong> : vos actions (A), vos mouvements (Mvt), vos points de vie (PV)... Surveillez vos <strong>Mvt</strong> : ils baissent à chaque déplacement.",
        ],
        'deplete_movements' => [
            'Épuisez vos mouvements',
            "<strong>Déplacez-vous jusqu'à ne plus avoir de mouvements</strong>, et regardez le compteur <strong>Mvt</strong> baisser.",
        ],
        'movements_depleted_info' => [
            'Plus de mouvements !',
            "Vous n'avez plus de mouvements ! En jeu, vous les récupérez à chaque nouveau tour, toutes les 18 heures. Pour la suite du tutoriel, nous vous les rendons tout de suite.",
        ],
        'actions_intro' => [
            'Les actions',
            'En plus des mouvements, vous avez des <strong>actions (A)</strong>. Elles vous servent à fouiller, à attaquer, à lancer des sorts...',
        ],
        'click_yourself' => [
            'Vos actions',
            "<strong>Cliquez sur votre personnage</strong> pour voir ce qu'il peut faire.",
        ],
        'actions_panel_info' => [
            "Le panneau d'actions",
            "Vos <strong>actions</strong> s'affichent en bas de l'écran, une icône pour chacune. La plupart coûtent des A. Commençons par récolter du bois.",
        ],
        'close_card_for_tree' => [
            "Direction l'arbre",
            'Il y a un arbre tout près. Pour récolter son bois, vous devez être sur une <strong>case voisine</strong>. Allons-y !',
        ],
        'walk_to_tree' => [
            "Approchez-vous de l'arbre",
            "<strong>Déplacez-vous</strong> jusqu'à une case voisine de l'arbre.",
        ],
        'observe_tree' => [
            "Regarder l'arbre",
            "<strong>Cliquez sur l'arbre</strong> pour voir sa fiche.",
        ],
        'tree_info' => [
            'Un arbre récoltable',
            "La fiche de l'arbre indique <strong>Récoltable</strong> : vous pouvez y prendre du bois.",
        ],
        'click_yourself_for_gather' => [
            'À vous de jouer',
            '<strong>Cliquez sur votre personnage</strong> pour retrouver vos actions.',
        ],
        'use_fouiller' => [
            'Fouiller',
            '<strong>Cliquez sur Fouiller</strong> pour récolter du bois, puis cliquez une seconde fois pour confirmer. Toutes les actions fonctionnent ainsi.',
        ],
        'action_consumed' => [
            'Une action dépensée',
            'Vous avez récolté du <strong>bois</strong> ! Fouiller vous a coûté <strong>1 A</strong>. Comme vos mouvements, vos A reviennent à chaque nouveau tour.',
        ],
        'open_inventory' => [
            'Votre inventaire',
            '<strong>Ouvrez votre inventaire</strong>, dans le menu de gauche, pour voir le bois récolté.',
        ],
        'inventory_wood' => [
            'Du bois !',
            'Voici votre <strong>bois</strong>. Tout ce que vous récoltez arrive dans votre inventaire, et vous pourrez vous en servir pour fabriquer des objets.',
        ],
        'close_inventory' => [
            'Retour au jeu',
            "<strong>Cliquez sur la croix</strong> pour fermer l'inventaire et revenir au jeu.",
        ],
        'combat_intro' => [
            'Le combat',
            "Passons au <strong>combat</strong> ! Il faut savoir se battre pour survivre dans le monde d'Olympia. Un adversaire vous attend pour vous entraîner.",
        ],
        'enemy_spawned' => [
            'Votre adversaire',
            "Voici une <strong>âme d'entraînement</strong>. Vous ne risquez rien : elle est là pour vous apprendre à combattre.",
        ],
        'walk_to_enemy' => [
            "Approchez-vous de l'âme",
            "<strong>Déplacez-vous</strong> jusqu'à une case voisine de l'âme d'entraînement, pour l'attaquer au corps à corps.",
        ],
        'click_enemy' => [
            'Choisir sa cible',
            "<strong>Cliquez sur l'âme d'entraînement</strong> pour voir sa fiche et vos attaques possibles.",
        ],
        'attack_enemy' => [
            'Attaquez !',
            "<strong>Cliquez sur Corps à corps</strong>, puis cliquez une seconde fois pour confirmer l'attaque.",
        ],
        'attack_result' => [
            "Le résultat de l'attaque",
            "Le <strong>résultat</strong> de votre attaque s'affiche dans la fiche de l'âme. Sur son portrait, la <strong>partie rouge</strong> représente les PV qu'elle a perdus.",
        ],
        'tutorial_complete' => [
            'Tutoriel terminé !',
            "<strong>Félicitations, vous avez terminé le tutoriel !</strong> Vous savez maintenant vous déplacer, récolter des ressources et combattre. Bonne aventure dans le monde d'Olympia !",
        ],
    ];

    /** @var array<string, string> step => hint shown after a wrong move */
    private const HINTS = [
        'meet_gaia' => 'Cliquez sur Gaïa pour voir sa fiche',
        'close_card' => 'Cliquez sur la case en surbrillance',
        'deplete_movements' => "Déplacez-vous jusqu'à ne plus avoir de mouvements",
        'walk_to_tree' => "Allez sur une case voisine de l'arbre",
        'use_fouiller' => 'Cliquez sur Fouiller, puis une seconde fois pour confirmer',
        'attack_enemy' => 'Cliquez sur Corps à corps, puis une seconde fois pour confirmer',
        'open_inventory' => 'Ouvrez votre inventaire, dans le menu de gauche',
        'close_inventory' => "Cliquez sur la croix pour fermer l'inventaire",
    ];

    public function getDescription(): string
    {
        return 'Tutorial: clearer texts, attack result shown on the whole card';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TEXTS as $step => [$title, $text]) {
            $this->addSql(
                "UPDATE tutorial_steps SET title = ?, text = ? WHERE version = '1.0.0' AND step_id = ?",
                [$title, $text, $step]
            );
        }
        foreach (self::HINTS as $step => $hint) {
            $this->addSql(
                "UPDATE tutorial_step_validation v JOIN tutorial_steps s ON s.id = v.step_id
                    SET v.validation_hint = ? WHERE s.version = '1.0.0' AND s.step_id = ?",
                [$hint, $step]
            );
        }
        $this->pointAttackResultAt('#ajax-data .hud-sel');
    }

    public function down(Schema $schema): void
    {
        // The former texts are not brought back: the new ones fit the same steps
        $this->pointAttackResultAt('#red-filter');
    }

    private function pointAttackResultAt(string $selector): void
    {
        $this->addSql(
            "UPDATE tutorial_step_ui u JOIN tutorial_steps s ON s.id = u.step_id
                SET u.target_selector = ? WHERE s.version = '1.0.0' AND s.step_id = 'attack_result'",
            [$selector]
        );
    }
}
