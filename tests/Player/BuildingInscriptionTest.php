<?php

namespace Tests\Player;

use App\Service\BuildingService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/**
 * Ce qu'une entité a à dire vit déjà quelque part : `players.text`, le
 * message du jour. Un bâtiment ÉTANT une ligne de `players`, il a la
 * colonne — et au recensement de l'expérimental, ses 13 549 bâtiments
 * portaient tous le même texte, le défaut de création. La place était
 * donc libre : l'inscription d'une pancarte n'est pas un champ de plus,
 * c'est le MDJ d'un objet.
 *
 * D'où la seule subtilité à tenir : tant que le texte vaut ce défaut,
 * l'objet n'a RIEN à dire — sans quoi les 13 549 murs du monde se
 * mettraient à afficher « Je suis nouveau, frappez-moi! ».
 */
#[Group('entities-baseline')]
class BuildingInscriptionTest extends LegacyPlayerFixtureTestCase
{
    public function testTheCreationDefaultIsNotAnInscription(): void
    {
        $entity = $this->createRealPlayer('GmInscr');
        $entity->get_data();

        $this->assertSame(
            BuildingService::DEFAULT_TEXT,
            trim((string) $entity->data->text),
            'une entité neuve porte bien le défaut'
        );
        $this->assertSame(
            '',
            BuildingService::inscriptionOf($entity),
            'et ce défaut ne compte pas comme quelque chose à lire'
        );
    }

    public function testATextWrittenOnTheEntityIsItsInscription(): void
    {
        $entity = $this->createRealPlayer('GmInscr');
        $entity->get_data();

        $this->link->executeStatement(
            'UPDATE players SET text = ? WHERE id = ?',
            ['Route de Thèbes, trois lieues.', (int) $entity->id]
        );
        \App\Service\Map\BoardChanges::viewer((int) $entity->id);

        $reloaded = \App\Factory\PlayerFactory::legacy((int) $entity->id);
        $reloaded->get_data();

        $stored = BuildingService::inscriptionOf($reloaded);

        /* get_data() sert le MDJ encodé en entités — comportement de
         * longue date, que Str::richText rend inerte sans le réencoder
         * (double_encode: false). On lit donc le texte au travers. */
        $this->assertSame(
            'Route de Thèbes, trois lieues.',
            html_entity_decode($stored, ENT_QUOTES, 'UTF-8'),
            'la virgule ne découpe plus rien : c\'est une colonne de texte'
        );
        $this->assertStringContainsString(',', $stored, 'et elle traverse le stockage intacte');
    }

    /**
     * Un bâtiment neuf se tait : rien n'est encore inscrit dessus. La
     * phrase de création a du sens pour un personnage qui vient de
     * naître, aucune pour un mur — et elle occupe l'emplacement de
     * l'inscription.
     */
    public function testANewBuildingSaysNothingAtAll(): void
    {
        $this->requireBuildingsOrSkip();
        [$x, $y] = $this->farTile();
        $id = $this->placeStructure('palissade', $x, $y);

        $building = \App\Factory\PlayerFactory::legacy($id);
        $building->get_data();

        $this->assertSame('', trim((string) $building->data->text), 'aucun texte à la pose');
        $this->assertSame('', BuildingService::inscriptionOf($building));
    }

    /**
     * La carte de la case rendait le texte brut de l'entité : l'épitaphe
     * s'y lisait en entier à côté d'un bouton « Trop loin pour lire ». Les
     * deux plateaux lisent le profil, qui dit la distance à la place.
     */
    public function testTooFarAwayTheCardTellsTheDistanceNotTheInscription(): void
    {
        $this->requireBuildingsOrSkip();
        [$x, $y] = $this->farTile();
        $id = $this->placeStructure('palissade', $x, $y);
        $this->link->executeStatement('UPDATE players SET text = ? WHERE id = ?', ['Ci-gît le secret.', $id]);
        \App\Service\Map\BoardChanges::viewer($id);
        $viewer = $this->loadedCharacter((int) $this->createRealPlayer('GmLecteur')->id);

        $profile = \App\ReadModel\EntityProfile::of($viewer, $id);

        $this->assertStringContainsString(BuildingService::OUT_OF_REACH_NOTICE, $profile->textHtml());
        $this->assertStringNotContainsString('secret', $profile->textHtml());
        $this->assertSame(['notice' => BuildingService::OUT_OF_REACH_NOTICE], $profile->text());
    }

    /**
     * La portée tient de la NATURE de l'objet ; l'exemplaire ne fait
     * qu'y déroger. NULL veut donc dire « comme son type », pas
     * « non » — sans cette distinction, changer le défaut d'un type ne
     * rattraperait jamais ce qui est déjà posé.
     */
    public function testRangeComesFromTheKindUnlessTheOneAtHandDisagrees(): void
    {
        $this->requireBuildingsOrSkip();
        [$x, $y] = $this->farTile();
        $id = $this->placeStructure('palissade', $x, $y);

        $service = new BuildingService();
        $building = \App\Factory\PlayerFactory::legacy($id);
        $building->get_data();

        $before = (int) $this->link->fetchOne("SELECT readable_from_afar FROM races WHERE name = 'palissade'");

        try {
            $this->link->executeStatement("UPDATE races SET readable_from_afar = 1 WHERE name = 'palissade'");
            $this->refreshRaceCatalog();

            $this->assertNull($service->getDetails($id)?->isReadableFromAfar(), 'aucune exception à la pose');
            $this->assertTrue(
                BuildingService::readsFromAfar($building, $service->getDetails($id)),
                'sans exception, l\'exemplaire suit sa nature'
            );

            $service->setReadableFromAfar($id, false);
            $this->assertFalse(
                BuildingService::readsFromAfar($building, $service->getDetails($id)),
                'et l\'exception l\'emporte quand elle est posée'
            );

            $service->setReadableFromAfar($id, null);
            $this->assertTrue(
                BuildingService::readsFromAfar($building, $service->getDetails($id)),
                'la retirer rend l\'exemplaire à sa nature'
            );
        } finally {
            $this->link->executeStatement(
                'UPDATE races SET readable_from_afar = ? WHERE name = ?',
                [$before, 'palissade']
            );
            $this->refreshRaceCatalog();
        }
    }

    /**
     * Le read model de la console des bâtiments doit distinguer les
     * trois états : la clé manquait, et la page d'édition tombait sur
     * un « Undefined array key » à chaque ouverture.
     */
    public function testTheAdminReadModelCarriesTheThreeStates(): void
    {
        $this->requireBuildingsOrSkip();
        [$x, $y] = $this->farTile();
        $id = $this->placeStructure('palissade', $x, $y);

        $service = new BuildingService();
        $rowOf = static function (array $rows, int $id): ?array {
            foreach ($rows as $row) {
                if ($row['id'] === $id) {
                    return $row;
                }
            }

            return null;
        };

        $row = $rowOf($service->listBuildings(), $id);
        $this->assertIsArray($row);
        $this->assertArrayHasKey('readable_from_afar', $row, 'la clé attendue par la page d\'édition');
        $this->assertNull($row['readable_from_afar'], 'à la pose, aucun choix : il suit son type');

        $service->setReadableFromAfar($id, false);
        $this->assertFalse($rowOf($service->listBuildings(), $id)['readable_from_afar'], 'un non explicite');

        $service->setReadableFromAfar($id, true);
        $this->assertTrue($rowOf($service->listBuildings(), $id)['readable_from_afar'], 'un oui explicite');
    }

    public function testAnEmptyTextSaysNothing(): void
    {
        $entity = $this->createRealPlayer('GmInscr');
        $entity->get_data();

        $this->link->executeStatement('UPDATE players SET text = ? WHERE id = ?', ['   ', (int) $entity->id]);
        \App\Service\Map\BoardChanges::viewer((int) $entity->id);

        $reloaded = \App\Factory\PlayerFactory::legacy((int) $entity->id);
        $reloaded->get_data();

        $this->assertSame('', BuildingService::inscriptionOf($reloaded));
    }
}
