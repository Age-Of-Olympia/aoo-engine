<?php
/** What the pages of the Monstres menu share: the settings forms and the notice of a disabled module. */

use App\Module\Module;
use App\Module\Modules;
use App\Monster\MonsterRules;
use App\Service\CsrfProtectionService;

/** @param string $page where the form comes back to */
function saveMonsterRules(string $page): void
{
    if (!isset($_POST['rules_save'])) {
        return;
    }
    handleAdminPost($page, static function (): string {
        $rules = new MonsterRules();
        foreach (array_intersect_key($_POST, MonsterRules::LEAST) as $name => $value) {
            $rules->set($name, (int) $value);
        }

        return 'Réglages enregistrés.';
    });
}

/** @param array<string, array<string, array{0: string, 1: string}>> $cards card => setting => label, help */
function monsterRuleCards(array $cards): string
{
    $rules = new MonsterRules();
    $token = (new CsrfProtectionService())->renderTokenField();
    $html = '';
    foreach ($cards as $title => $fields) {
        $inputs = '';
        foreach ($fields as $name => [$label, $help]) {
            $inputs .= formField($label, formInput($name, (string) $rules->get($name), 'type="number" min="' . MonsterRules::LEAST[$name] . '"'), 'form-group col-md-4 mb-3', $help);
        }
        $html .= formCard($title, '<form method="post">' . $token . '<div class="form-row">' . $inputs . '</div>'
            . '<button class="btn btn-primary" name="rules_save" value="1">Enregistrer</button></form>');
    }

    return $html;
}

/** Said at the top of each page while the module is off. */
function monsterModuleNotice(): string
{
    return Modules::used(Module::Monsters) ? '' : '<div class="alert alert-warning">Le module Monstres est désactivé :'
        . ' les monstres n\'apparaissent pas et ne bougent pas. Pour l\'activer : <a href="/admin/modules.php">Administration › Modules</a>.</div>';
}
