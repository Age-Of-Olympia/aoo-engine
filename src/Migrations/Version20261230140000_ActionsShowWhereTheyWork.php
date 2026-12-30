<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Every distance and weapon condition now decides whether its action shows
 * (action_conditions.display_context), as melee and distance already did:
 * the panel lists what works on the target, the rest is behind its button.
 */
final class Version20261230140000_ActionsShowWhereTheyWork extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Les conditions de distance et d'arme décident aussi de l'affichage du bouton";
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE action_conditions SET display_context = 1 WHERE conditionType IN ('RequiresDistance', 'RequiresWeaponType')");
    }

    /** Back to the actions that carried the flag before. */
    public function down(Schema $schema): void
    {
        $this->addSql(
            "UPDATE action_conditions ac JOIN actions a ON a.id = ac.action_id SET ac.display_context = 0
              WHERE ac.conditionType = 'RequiresWeaponType'
                 OR (ac.conditionType = 'RequiresDistance'
                     AND a.name NOT IN ('consacrer', 'distance', 'donner', 'ecrire', 'fermer', 'melee', 'ouvrir', 'venerer'))"
        );
    }
}
