# Conventions de code & glossaire

Décisions d'équipe (revue du 2026-07-18) — la référence quand un choix
de nommage ou de structure se pose. Complète CLAUDE.md (qui reste la
référence outillage/process).

## Langue

- **Identifiants en ANGLAIS** : classes, méthodes, colonnes, clés de
  config (`NpcAdminService`, `WearService`, `display_context`…).
- **Chaînes visibles en FRANÇAIS** : UI du jeu, admin, messages
  d'erreur joueurs, flashs.
- Les commentaires/docblocks peuvent être en français (le pourquoi
  s'adresse à l'équipe) — l'anglais hérité n'est pas retraduit.
- `wear` = **usure** (wear and tear), c'est le terme anglais correct ;
  ne pas renommer en « usage » — `usage` est déjà l'un des
  déclencheurs d'usure (utilisation).

## Vocabulaire entités

- La table `players` contient TOUTES les entités du monde (personnages,
  PNJ, bâtiments, objets uniques) — nom hérité, on ne la renomme pas.
- Le code NEUF dit **entity** (`GameEntity`, `PlayerFactory::
  gameEntity`, `getNextEntityId`…) ; le legacy garde `Player` jusqu'à
  son remplacement progressif (strangler). Renommer opportunément les
  variables trompeuses quand on touche au code, pas de big-bang.

## Sources uniques (DRY)

- **Caracs** : `App\Enum\Caracs::KEYS` — jamais de liste littérale
  `['a', 'mvt', …]`. La constante globale `CARACS` garde les libellés
  UI ; l'égalité des clés est épinglée par
  `tests/Various/CaracsSingleSourceTest`.
- **Types d'objets câblés** : `Classes\Item::TYPE_CONSTRUCTIBLE` /
  `TYPE_STRUCTURE`.
- **Catégories d'entités** : `App\Enum\EntityCategory`
  (character/structure) — tout `player_type` se mappe par
  `fromPlayerType()`, jamais de comparaison littérale éparpillée.
- **Règle d'ouverture d'un bâtiment** :
  `BuildingService::closureReason()` — unique.

## Pas de données dans le code

Le code applique des règles ; la base contient ce qui les règle. Un
animateur ou un admin change l'équilibre du jeu sans développeur ni
déploiement.

- **En base, avec un écran d'admin** : chiffres d'équilibre (portées,
  chances, seuils, durées, coûts), catalogues (types, recettes, plats,
  tempéraments), textes propres à un élément du catalogue, et tout nom
  précis de race, d'objet, d'action ou d'effet.
- **Dans le code** : l'algorithme, les constantes mathématiques, les
  limites techniques (attente d'un verrou, taille d'un cache) et les
  phrases générales de l'interface.
- **La question à se poser** : « quelqu'un voudra-t-il changer cette
  valeur pour équilibrer le jeu ? » Si oui, elle va en base.
- **Où la ranger** : une propriété d'un élément va dans une colonne de
  son catalogue ; une liste va dans sa propre table ; un réglage isolé
  va dans `admin_settings`.
- **La migration crée les tables et les réglages sans lesquels le code
  ne démarre pas**, rien d'autre. Le code ne garde pas de valeur par
  défaut en double : si un réglage manque, il lève une erreur.
- **Le contenu vit dans `aoo-game-data`**, dossier `bundles/` : objets,
  recettes, créatures, plats, règles de mélange et leurs images. Il
  s'importe depuis l'admin. Les tests ont leur propre contenu, dans
  `tests/Fixtures/`.
- **Un comportement propre à un élément est une colonne**, jamais un
  test sur son nom (`if ($type === 'feu_camp')`).

Exemples : `src/Cooking/` et `src/Monster/MonsterRules.php`.

## Accès aux données

Trois styles cohabitent aujourd'hui ; le code neuf suit la règle
ci-dessous.

- **Lectures et écritures en masse : DBAL** (`$em->getConnection()`),
  en requêtes préparées. Pour une lecture répétée dans une même
  requête web, passer par `App\Database\QueryCache::remember()`, qui
  relance la lecture dès qu'une écriture modifie une de ses tables.
- **Édition d'un catalogue (admin, bundles) : ORM**, avec les entités
  et `flush()`.
- **`Classes\Db` : aucun nouvel appel.** Quand on modifie du code qui
  l'utilise, on le remplace si c'est sans risque.

## Commentaires

- Un commentaire explique ce que le code ne PEUT PAS dire (une
  contrainte, un ordre d'opérations critique, un pourquoi) — si le
  code est bon, il n'a généralement pas besoin de commentaire :
  préférer un meilleur nom ou une extraction à un commentaire.
- JAMAIS de commentaires d'avancement : « Phase 1c », « TODO chantier »,
  « nouveau depuis la revue », références aux MR/étapes de dev — ils
  parlent au relecteur d'un jour, pas au lecteur de dans six mois.
  L'historique vit dans git et les design docs, pas dans le code.
- Les mentions « Phase … » héritées du chantier entités/objets sont à
  purger au fil des ménages.

## Pages d'admin

- Pattern : la page **rend** (GET), son compagnon `-save.php` **mute**
  (POST, CSRF, PRG + flash), accès via `layout.php`
  (AdminMenuAccessService).
- HTML : passer par les composants de `admin/helpers.php` —
  `renderSelectOptions()` / `formSelect()` / `formField()` /
  `renderTable()`… — plutôt que concaténer le même markup dans chaque
  page. Faire GROSSIR cette bibliothèque au besoin ; on ne prendra un
  moteur de templates que si elle ne suffit plus.
- Toute donnée échappée par `e()` (ENT_QUOTES) ; texte libre dans un
  `onclick`/`onsubmit` : passer par `json_encode` (une apostrophe casse
  la garde sinon).
- Toute entité de configuration a le cycle complet : liste + édition +
  **création** + export/import de bundles JSON (registres ImportExport,
  clé naturelle `name`).

## Glossaire

| Terme | Sens |
|---|---|
| **Baseline** | Photographie du comportement existant, figée par un test AVANT de refactorer : le refactoring doit laisser le comportement identique au bit près. Classes suffixées `…BaselineTest`, groupes PHPUnit `entities-baseline` / `items-baseline`. On dit « baseline », jamais « golden master » : le jargon anglais ne porte rien pour l'équipe. |
| **Strangler** | Remplacement progressif d'un god class (Classes/Player) : le neuf pousse autour du vieux, méthode par méthode, jusqu'à l'étouffer — jamais de réécriture big-bang. |
| **STI** | Single Table Inheritance : une table (`players`), un discriminateur (`player_type`), plusieurs classes (Character/Structure…). |
| **Satellite** | Table 1:1 qui complète une ligne `players` pour un type d'entité (`buildings`, `resources`) — le « component pattern ». |
| **Pseudo-race** | Ligne `races` non jouable portant les stats de base d'un type de structure (PV max d'une palissade). |
| **Bundle** | Export/import JSON d'une entité de configuration (race, faction, dialogue, objet, recette…) par clé naturelle `name` — le véhicule des données entre environnements. |
| **Seed** | Migration ou page admin qui recopie les JSON legacy vers la base (une fois) — la base devient la source de vérité. |
| **Bourse** | Présentation « posé au sol » d'un objet (sprite de loot, ramassé en marchant) — l'un des deux états-monde, l'autre étant « construit » (entité). |
| **Instance** | Ligne `item_instances` : un exemplaire individualisé d'un objet (usure, nom, créateur) — né par promotion paresseuse depuis la pile. |
| **Édifice / Obstacle** | Natures d'un type de structure (`races.structure_nature`) : l'édifice a une porte (Ouvert/Fermé, dialogue) ; l'obstacle est un mur construit (is_open = future passabilité). |
| **Contexte d'affichage** | `action_conditions.display_context` : condition évaluée AU RENDU — le bouton d'action n'apparaît que si elle passe. |
