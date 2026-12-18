<?php

namespace App\Service\Action;

use App\Entity\Action;
use App\Factory\EntityManagerFactory;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

final class ActionCreateService
{
    private EntityManagerInterface $entityManager;

    public function __construct(?EntityManagerInterface $entityManager = null)
    {
        $this->entityManager = $entityManager ?? EntityManagerFactory::getEntityManager();
    }

    /**
     * The action types that can be created, key => display label.
     *
     * @return array<string, string>
     */
    public function availableTypes(): array
    {
        $types = [];
        foreach (array_keys((new ActionTypeRegistry())->concreteTypes()) as $type) {
            $types[(string) $type] = ucfirst((string) $type);
        }

        return $types;
    }

    /**
     * Create a new, empty action of the given type. text is NOT NULL on the
     * table so it defaults to ''; the icon (a catalogue icon class, e.g.
     * ra-crossed-swords) and category are optional.
     */
    public function create(string $type, string $name, string $displayName, int $level, ?string $category = null, string $icon = '', ?string $iconColor = null): Action
    {
        if (!isset((new ActionTypeRegistry())->concreteTypes()[$type])) {
            throw new InvalidArgumentException("Type d'action inconnu : {$type}.");
        }

        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException("Le nom de l'action est requis.");
        }

        $icon = trim($icon);
        (new IconCatalog())->assertKnown($icon);

        $action = new Action($type);
        $action->setName($name);
        $action->setDisplayName(trim($displayName) !== '' ? trim($displayName) : $name);
        $action->setLevel($level);
        $action->setIcon($icon);
        $action->setIconColor(\App\View\Action\ActionIconPalette::hex($iconColor) !== null ? $iconColor : null);
        $action->setText('');
        if ($category !== null && trim($category) !== '') {
            $action->setCategory(trim($category));
        }

        $this->entityManager->persist($action);
        $this->entityManager->flush();

        return $action;
    }
}
