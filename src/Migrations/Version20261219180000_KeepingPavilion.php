<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Game data for the underworld's keeping counter: the Pavillon de Charon,
 * a building three cells by three copied from the workshop so every other
 * column keeps a sane value, its dialogue that leads to the keeping tab,
 * and its keeping rules (three objects, 10, 20 then 30 mycelium). Its picture is uploaded in admin → Découpes →
 * Images, which cuts it into its pieces.
 */
final class Version20261219180000_KeepingPavilion extends AbstractMigration
{
    /** Three rows of three, from the top-left cell; the roof row covers, the rest blocks */
    private const OFFSETS = '[[0,0],[1,0],[2,0],[0,-1],[1,-1],[2,-1],[0,-2],[1,-2],[2,-2]]';
    private const ROLES = '["cover","cover","cover","block","block","block","block","block","block"]';

    /** Charon's words, and the way to his counter */
    private const DIALOG = [[
        'id' => 'bonjour',
        'text' => 'Charon vous toise, PLAYER_NAME. « Hadès aime les champignons. Pour quelques mycéliums, j\'enregistre ce que vous ne voulez pas perdre, trois objets au plus : vous mourrez sans les lâcher. Les désenregistrer ne coûte rien. »',
        'options' => [['url' => 'merchant.php?targetId=TARGET_ID&keep', 'text' => 'Je veux <font color=\'#f39c12\'>enregistrer</font> un objet auprès de Charon.']],
    ]];

    public function getDescription(): string
    {
        return 'Pavillon de Charon : le bâtiment des Champs Élysées, 3 × 3 cases';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TEMPORARY TABLE pavilion_race AS SELECT * FROM races WHERE name = 'atelier' LIMIT 1");
        $this->addSql('ALTER TABLE pavilion_race MODIFY id INT NULL');
        $this->addSql("UPDATE pavilion_race SET id = NULL, code = 'PAVILLON_CHARON', name = 'pavillon_charon', label = 'Pavillon de Charon',
            description = 'Charon y garde, contre quelques champignons, l''objet qu''un mort ne veut pas perdre.',
            lockable = 0, build_work = 0, default_dialog = 'charon'");
        $this->addSql("INSERT INTO races SELECT * FROM pavilion_race WHERE NOT EXISTS (SELECT 1 FROM races WHERE name = 'pavillon_charon')");
        $this->addSql('DROP TEMPORARY TABLE pavilion_race');
        $this->addSql(
            "INSERT INTO dialogs (name, npc_name, type, custom, dialog_data, is_active)
             SELECT 'charon', 'Charon', 'building', '', ?, 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM dialogs WHERE name = 'charon')",
            [json_encode(self::DIALOG, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
        $this->addSql(
            "INSERT IGNORE INTO keeping_rules (building_type, mode, label, slots, price_item, price_step, release_price)
             VALUES ('pavillon_charon', 'register', 'Enregistrés auprès de Charon', 3, 'mycelium', 10, 0)"
        );
        $this->addSql(
            "INSERT IGNORE INTO entity_type_footprints (type_name, w, h, offsets, roles) VALUES ('pavillon_charon', 3, 3, '" . self::OFFSETS . "', '" . self::ROLES . "')"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM entity_type_footprints WHERE type_name = 'pavillon_charon'");
        $this->addSql("DELETE FROM races WHERE name = 'pavillon_charon'");
        $this->addSql("DELETE FROM dialogs WHERE name = 'charon'");
        $this->addSql("DELETE FROM keeping_rules WHERE building_type = 'pavillon_charon'");
    }
}
