<?php

namespace Tests\Action\Schema;

use App\Factory\EntityManagerFactory;
use App\Service\Action\ActionTypeEditService;
use App\Service\Action\ActionTypeRegistry;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
class ActionTypeEditServiceTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = EntityManagerFactory::getEntityManager()->getConnection();
        $this->connection->beginTransaction();
        ActionTypeRegistry::forget();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        ActionTypeRegistry::forget();
    }

    public function testACreatedTypeInheritsFromItsParent(): void
    {
        (new ActionTypeEditService())->create('lancer', 'Lancer', 'distance');

        $registry = new ActionTypeRegistry();
        $this->assertSame(['lancer', 'distance', 'attack'], $registry->ancestryForTypeKey('lancer'));
        $this->assertArrayHasKey('lancer', $registry->concreteTypes());
    }

    public function testTheSettingsAreSaved(): void
    {
        (new ActionTypeEditService())->save('rest', 'Sieste', 'gesture', false, true, true);

        $row = (new ActionTypeRegistry())->row('rest');
        $this->assertSame(['parent_key' => 'gesture', 'label' => 'Sieste', 'is_abstract' => false, 'anti_berserk' => true, 'hide_on_success' => true], $row);
    }

    public function testATypeCannotMoveUnderItsOwnSubtype(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ActionTypeEditService())->save('attack', 'Attaque', 'melee', true, true, false);
    }

    public function testATypeWithActionsCannotBecomeAGroupingType(): void
    {
        $type = (string) $this->connection->fetchOne('SELECT type FROM actions LIMIT 1');

        $this->expectException(InvalidArgumentException::class);

        (new ActionTypeEditService())->save($type, 'X', null, true, false, false);
    }

    public function testAnExistingKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ActionTypeEditService())->create('melee', 'Mêlée', null);
    }

    public function testAKeyWithCapitalsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ActionTypeEditService())->create('Lancer', 'Lancer', null);
    }
}
