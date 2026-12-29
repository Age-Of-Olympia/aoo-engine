<?php
/** What the pages of the Cuisine menu share: the controls of their lists, the list forms and the notice of a disabled module. */

use App\Cooking\CookingCatalog;
use App\Cooking\CookingEditor;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\CsrfProtectionService;

const COOKING_LIST_INTRO = 'Pour ajouter une ligne, on remplit une des lignes vides en bas de la liste. Pour supprimer une ligne, on efface son nom ou son code.';

/** @param string $page where the form comes back to */
function saveCookingList(string $page): void
{
    if (isset($_POST['list_save'])) {
        handleAdminPost($page, static function (): string {
            (new CookingEditor())->saveList((string) $_POST['list_save'], postedLines());

            return 'Liste enregistrée.';
        });
    }
}

/** @return array<string, \Closure> the controls of the list columns; `named` and `choice` make one from their options */
function cookingControls(): array
{
    return [
        'number' => static fn (string $name, string $value): string => formInput($name, $value, 'type="number" min="0" style="width:5rem"'),
        'text' => static fn (string $name, string $value): string => formInput($name, $value, 'maxlength="255" style="min-width:11rem"'),
        // The game's own name, to read next to the code: it is set on the item or the building
        'shown' => static fn (string $name, string $value): string => e($value),
        'named' => static fn (string $list): \Closure => static fn (string $name, string $value): string => formInput($name, $value, 'list="' . $list . '" autocomplete="off"'),
        'choice' => static fn (array $options, string $none): \Closure => static fn (string $name, string $value): string
            => formSelect($name, $options, $value === '' ? null : $value, $none, 'class="form-control" style="min-width:9rem"'),
        'yesNo' => static fn (string $name, string $value): string => formSelect($name, ['1' => 'oui', '0' => 'non'], $value === '' ? '0' : $value),
        'itemLink' => static fn (string $name, string $value): string => $value === '' ? ''
            : '<a class="btn btn-sm btn-outline-secondary" href="/admin/items.php?action=edit&id=' . (int) $value . '">Modifier son effet</a>',
    ];
}

/** @param array<string, array{0: string, 1: string, 2: array<string, array{0: string, 1: callable(string, string): string}>}> $lists table => title, help, columns */
function cookingListCards(array $lists): string
{
    $catalog = new CookingCatalog();
    $token = (new CsrfProtectionService())->renderTokenField();
    $cards = '';
    foreach ($lists as $list => [$title, $help, $columns]) {
        $cards .= formCard($title, '<form method="post">' . $token . ($help === '' ? '' : '<p class="text-muted">' . $help . '</p>')
            . renderLineEditor($columns, $catalog->lines($list))
            . '<button class="btn btn-primary" name="list_save" value="' . $list . '">Enregistrer</button></form>');
    }

    return $cards;
}

/** @return array<string, string> code => name, for a list of kinds */
function cookingKinds(string $list): array
{
    return array_column((new CookingCatalog())->lines($list), 'label', 'code');
}

/** @return array<string, string> */
function cookingFlavours(): array
{
    $codes = array_keys((new CookingCatalog())->flavourHints());

    return array_combine($codes, $codes);
}

function cookingItemsDatalist(): string
{
    return renderDatalist('cooking-items', EntityManagerFactory::getEntityManager()->getConnection()
        ->fetchAllKeyValue('SELECT name, MAX(label) FROM items GROUP BY name ORDER BY name'));
}

/** Said at the top of each page while the module is off. */
function cookingModuleNotice(): string
{
    return Modules::used(Module::Cooking) ? '' : '<div class="alert alert-warning">Le module Cuisine est désactivé.'
        . ' Pour l\'activer : <a href="/admin/modules.php">Administration › Modules</a>.</div>';
}
