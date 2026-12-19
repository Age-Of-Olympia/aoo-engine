<?php
use Classes\Command;
use Classes\Argument;
use App\Service\UnderworldSetupService;

/** Lays the rules of the new underworld (levels, biomes, exits) on the death plan. */
class EnfersCmd extends Command
{
    public function __construct()
    {
        parent::__construct('enfers', [new Argument('action', true)]);
        parent::setDescription(<<<EOT
Pose les règles des nouveaux Enfers sur le plan des morts : niveaux, biomes, sorties, porte du temple de Mylame.
Exemple:
> enfers        (ce qui sera fait)
> enfers apply  (le fait)
EOT);
    }

    public function accessKey(array $argumentValues): ?string
    {
        return 'console.enfers';
    }

    public function execute(array $argumentValues): string
    {
        $apply = strtolower(trim((string) ($argumentValues[0] ?? ''))) === 'apply';
        $report = implode('<br />', (new UnderworldSetupService())->run($apply));

        return $apply ? 'Fait.<br />' . $report : $report . '<br />Appliquer : enfers apply';
    }
}
