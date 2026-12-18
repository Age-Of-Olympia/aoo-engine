<?php

namespace App\Listener;

use App\Entity\OutcomeInstruction;
use App\Service\Action\ActionTypeDiscovery;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;

/** Fills the discriminator map of a hierarchy from its folder when Doctrine loads its root. */
class DiscriminatorMapListener
{
    private const ROOTS = [OutcomeInstruction::class];

    public function loadClassMetadata(LoadClassMetadataEventArgs $eventArgs): void
    {
        $metadata = $eventArgs->getClassMetadata();
        if (in_array($metadata->getName(), self::ROOTS, true)) {
            ActionTypeDiscovery::fillMetadata($metadata, $metadata->getName());
        }
    }
}
