# Panthéon, Temenos, Chœurs divins, révélations et chants divins

Proposition de mise en œuvre pour Age of Olympia, fondée sur `staging` au commit `37106739`. Les valeurs ci-dessous sont les réglages initiaux. Les décisions proposées pour les cas ouverts sont regroupées en fin de document.

## 1. Parcours du joueur

### Découvrir et choisir

Le menu ouvre **Panthéon**. Un personnage sans culte voit sa réserve de PF et une invitation à trouver un Temenos. La page ne révèle ni le nombre, ni le nom, ni les coordonnées des Dieux inconnus.

Au contact d'un Temenos, **Vénérer** découvre son Dieu une seule fois et rapporte 5 points d'affinité. Le premier Dieu devient favori automatiquement. Les découvertes suivantes conservent le favori et les PF. L'observation à distance, un Altar ordinaire ou une seconde visite ne débloquent rien.

### Présenter les portraits

- Afficher les PF communs une seule fois en haut de page. Garder la grille dans un ordre stable, par exemple l'ordre de découverte.
- Au-dessus de chaque portrait, placer le nom et une étoile. L'étoile pleine dorée identifie le favori. Une étoile vide le remplace en un clic, sans fenêtre de confirmation. Prévoir un libellé accessible « Choisir Athéna comme favorite », un état sélectionné et une commande au clavier. Confirmer le choix après enregistrement et conserver la position de défilement.
- Sur le portrait, faire monter depuis le bas un voile vert si l'affinité est positive, rouge si elle est négative. À zéro, le portrait reste intact. Hauteur proportionnelle à la valeur absolue divisée par la borne du signe concerné. Afficher aussi le score signé sur fond contrasté. À +50 le voile ne couvre que 5 % du portrait, le nombre doit donc rester lisible indépendamment de la couleur.
- Sous chaque portrait, afficher **Prier** et **Révélations**. Afficher **Chant divin** uniquement si l’affinité actuelle avec ce Dieu atteint le seuil du chant. Afficher **Chœur** uniquement si l’accès au salon est ouvert. L'action de prière reste soumise aux conditions du jeu. Rendre un refus compréhensible, notamment en cas de PA insuffisants.
- Sous la grille, afficher uniquement les règles d’affinité avec les valeurs administrées. Préciser à partir de quelle affinité le personnage peut consacrer un Altar, lancer un chant divin, recevoir les récompenses du culte vainqueur et rejoindre le Chœur. Indiquer dans quels cas une consécration rapporte de l’affinité. Les anecdotes se consultent dans la fenêtre **Révélations** de chaque divinité.
- Dans le menu des actions, **Prier** indique sa destination, par exemple « Prier Hermès ». Le bouton du portrait prie le Dieu de la carte sans déplacer l'étoile. À défaut de favori, orienter vers le Panthéon sans prélever d'action.
- Sur la carte, le bouton **Chant divin de [nom du Dieu favori]** apparaît dans les actions du personnage uniquement si son favori atteint le seuil. Pour chanter au nom d’un autre Dieu, le joueur utilise directement son portrait dans le Panthéon, sans changer de favori (section 8).
- Après prière, rafraîchir ensemble les PF, toutes les jauges, les droits et les boutons de Chœur. Depuis le Panthéon, indiquer le Dieu prié et les PF gagnés sans énumérer les bonus et malus d’affinité dans le message ni dans le journal. Les portraits affichent les scores actualisés. Sur la carte comme dans le Panthéon, afficher la prière réussie dans une fenêtre avec « Réussite ! » en bleu, sans détail des variations d’affinité. Utiliser le fond bleu habituel des réussites dans l’onglet « Évènements » uniquement. Le journal détaillé conserve son fond normal.

### Cas d'une divinité

Le personnage divin actif ne voit que lui-même, favori fixe, à +1 000. Son score ne varie jamais. La règle s'applique également lorsqu'un administrateur incarne ce personnage. Son statut seul ne lui ouvre aucun autre Chœur. La découverte d'un autre Dieu est refusée côté serveur.

## 2. Règles et administration

Ajouter **Foi → Panthéon** à côté de **Cultes** et **Récompenses**, noms actuels du menu. Utiliser une page de réglages distincte de la page joueur.

| Réglage | Défaut | Moment d'application |
|---|---:|---|
| Reprise des anciens fidèles | 50 | Affinité initiale avec le Dieu déjà vénéré, uniquement à la migration |
| Découverte | +5 | Première vénération validée au Temenos |
| Prière au Dieu choisi | +2 | Une fois par prière réussie |
| Prière à un autre Dieu | −1 | Pour chacun des autres Dieux connus |
| Chant lancé | +5 | Une fois pour le chanteur avec la divinité chantée |
| Chant lancé, autres divinités | −2 | Pour le chanteur avec chaque autre divinité connue |
| Chant reçu | +1 | Pour chaque autre personnage touché, uniquement avec la divinité chantée, même inconnue |
| Consécration | +50 | Uniquement si le Dieu choisi conquiert un plan libre ou conteste un plan contrôlé par un autre Dieu |
| Destruction | −75 | Pour le personnage responsable de la destruction d'un Altar consacré |
| Seuil de consécration | 0 | Affinité nulle ou positive avec le favori, avant de consommer les coûts |
| Seuil du chant divin | 100 | À l’affichage des boutons et au lancement du chant (lot 7) |
| Seuil des récompenses | 150 | Avec le Dieu du culte vainqueur au moment de la distribution |
| Seuil du Chœur | 250 | À chaque lecture et envoi |
| Bornes d'affinité ordinaire | −1 000 et +1 000 | Après chaque variation |
| Durée de visibilité du Chœur | 10 jours | À la lecture et à l'archivage |

Les seuils sont inclusifs. L'affinité donne un droit et ne se dépense pas. Conserver le tirage actuel de 1 à 3 PF par prière dans la réserve commune. Le catalogue livré définit pour la consécration un coût de 1 PA et 50 PF. Le seuil d’affinité avec le favori est configurable et ne peut pas être négatif.

Dans **Foi → Panthéon**, placer le champ « Affinité requise avec un Dieu pour entonner son chant divin » entre les seuils de consécration et de récompenses. Enregistrer sa valeur dans `admin_settings` sous la clé `pantheon_chant`. Dans le Panthéon des joueurs, afficher cette même valeur dans les **Règles d’affinité**, y compris avant la première découverte.

Utiliser `admin_settings` et un `PantheonSettingsService` sur le modèle de `ReputationSettingsService`. Valider les signes, les bornes, la durée positive et les seuils atteignables. Vérifier que les seuils suivent l’ordre de progression prévu (consécration ≤ chant divin ≤ récompenses ≤ Chœur). Garder le cas divin à +1 000 et garantir que le seuil du Chœur lui reste accessible. Avant une baisse de plafond, indiquer combien de scores seraient écrêtés et demander confirmation. Les nouveaux gains ne rejouent pas le passé.

Enregistrer le droit `faith.pantheon` dans `AdminMenuAccessService` et la page dans `admin_nav_tree()`. Les droits existants sur les cultes sont super-admin par défaut et peuvent être redéfinis. Imposer explicitement le contrôle super-admin sur les réglages, leur sauvegarde et les nouvelles mutations sensibles de Cultes. Vérifier les droits existants sur l'ensemble de la rubrique. Suivre `admin_layout`, `handleAdminPost`, CSRF, audit et retour après enregistrement. Tester le rendu à 390 px.

## 3. Modèle de données et reprise

Une ligne dans `cults` définit un personnage vénérable, quelle que soit sa race. Un PNJ de race `dieu` sans culte reste donc hors des listes de divinités. Conserver dans `players` le matricule, le nom, le portrait, la position et le solde de PF.

| Donnée proposée | Rôle et contraintes |
|---|---|
| `player_gods` | Une ligne par couple personnage–Dieu, clé primaire composée, affinité signée, meilleure affinité atteinte (`max_affinity`) et date de découverte. Index inverse sur Dieu, affinité et personnage pour les listes et distributions. |
| `cult_revelations` | Une anecdote par ligne. Identifiant stable, divinité, titre, texte, seuil d’affinité, ordre d’affichage, illustration facultative et texte alternatif. |
| `player_revelations` | Une ligne par anecdote acquise. Clé primaire composée de `player_id` et `revelation_id`, avec date de déblocage. Conserver ces lignes indépendamment des variations d’affinité. |
| `pending_god_penalties` | Solde signé et borné par personnage et divinité avant découverte. La colonne `penalty` cumule les gains de chants reçus, les malus de destruction et les variations accordées en animation. Aucun accès au culte via cette table. Solder la ligne lors de la première vénération. La simulation de la découverte applique ce même calcul au solde saisi, sans le consommer. |
| `pantheon_favorites` | Une ligne au plus par personnage, clé étrangère composée vers un couple découvert. Un favori ne peut désigner un Dieu inconnu. |
| `cults` | `god_id` INT signé, clé primaire vers `players.id`. `temenos_id` INT signé, facultatif et unique, référence également `players.id`. `color` VARCHAR(7) vaut `#000000` par défaut. Un Dieu peut avoir un culte avant la pose de son Temenos. |
| `choir_access_periods` | Personnage, Dieu, première séquence incluse et première séquence exclue, ouverte tant que le droit existe. Une seule période ouverte par couple. |
| `choir_messages` et `choir_messages_archive` | Dieu, séquence par culte, date UTC, texte, nom affiché figé, type de voix, couleur divine à l'envoi. Clé unique par Dieu et séquence, index temporel pour l'archivage. La colonne `player_id` conserve le matricule du personnage actif lors de l’envoi, y compris dans les archives. |

Regrouper le schéma et la reprise des données dans la migration Doctrine unique `Version20261226100000_Pantheon`, avec des identifiants signés compatibles avec les PNJ. Utiliser DBAL pour les lectures groupées et les mutations en masse, ORM pour les catalogues. Éviter les requêtes par portrait ou par message.

### Bonus et malus d’affinité en animation

Dans **Foi → Cultes → Consulter**, un animateur ayant accès aux cultes peut choisir un joueur ou un PNJ, même non fidèle, et saisir une variation entière non nulle accompagnée d’un message obligatoire. Les divinités conservent leur affinité fixe. Seul le culte choisi est concerné. Si la divinité est inconnue, la variation rejoint le solde en attente sans déclencher sa découverte.

Un évènement spécial à la position du personnage affiche le message de l’animateur. Le gain ou la perte après plafonnement figure dans les détails, selon la préférence du lecteur. Le personnage lit « Vous gagnez » ou « Vous perdez ». Les témoins à portée de perception voient le nom du personnage suivi de « gagne » ou « perd ». Si l’affinité ne peut plus varier dans ce sens, aucun évènement n’est publié.

### Catalogue des cultes (lot 1)

1. Recenser les cultes, les doublons et les références orphelines des Altars avant la bascule. Ne déduire aucun culte de la seule race.
2. Reprendre les cultes par migration Doctrine en conservant les matricules. Préserver les lignes déjà créées lors d’une reprise.
3. Centraliser les lectures dans `CultService` avec `isGod()`, `getCult()`, `getGods()`, `getCultByTemenos()` et `isTemenos()`. Pour les listes et agrégats, joindre directement `cults` sans filtre de race. Identifier les bâtiments dédiés indépendamment de leur affectation pour que `isTemenos()` reste vrai après désaffectation.
4. Confier à `CultAdminService` la création, l’attribution à un PNJ existant, la modification et le retrait dans **Foi → Cultes**. Empêcher les doublons par la clé primaire. Dans la consultation, afficher l’affinité actuelle de chaque fidèle actif. Seules les affinités strictement positives comptent pour cette divinité.
5. Basculer `BuildingService::gods()`, les éditeurs d’Altars, l’import `TiledMapService`, `FoiView` et `FaithRewardDistributionService`. Corriger l’aide de `scripts/tiled/display_buildings.php`. Vérifier qu’un culte d’une autre race est proposé et qu’un PNJ de race `dieu` sans culte est exclu.
6. Suspendre les modifications de cultes pendant la synchronisation finale. Vérifier la reprise sur une base existante et une installation neuve.

### Affiliations et retrait d’un culte

1. Avant la bascule, conserver la liste des personnages avec leur `players.godId` et leurs PF. Comparer les matricules non nuls au catalogue des cultes. Vérifier séparément les Altars. Une référence inconnue reste en place pour correction manuelle, sans attribuer un autre Dieu.
2. Pour chaque ancien fidèle dont le Dieu est repris dans `cults`, créer la découverte dans `player_gods` avec **50 d’affinité actuelle et 50 de record**, puis désigner ce Dieu comme favori dans `pantheon_favorites`. Dès la première connexion, le personnage peut prier son Dieu sans visiter le Temenos. Cette reprise gratuite ne déclenche pas le bonus de découverte de +5. Préserver les PF, les scores et les favoris déjà enregistrés. Un personnage sans affiliation ne reçoit aucune découverte. Une divinité conserve son propre culte à +1 000.
3. Réserver l'ancien `players.godId` à l'affiliation des Altars après transition. Migrer les lecteurs concernant les personnages, y compris fiche personnelle, fidèles en administration, simulateur et scripts de comparaison. Ne pas supprimer la colonne utilisée par les bâtiments.
4. Remplacer les chemins qui remettent les PF à zéro dans `Player::change_god()`, `SetGodOutcomeInstruction` et `CultAdminService::remove()`. Lors du retrait d'un culte, fermer ses accès, détacher son Temenos, neutraliser ses Altars et réaffecter le favori au plus ancien Dieu connu restant. Préserver les PF et les autres relations.

**Contrôle avant réouverture** — Rapprocher les anciennes affiliations valides des couples personnage–Dieu importés. Vérifier sur une copie de production que le portrait est présent et marqué favori, que les révélations publiées jusqu’au seuil 50 sont acquises, que les PF et les Altars sont inchangés et qu’une seconde exécution ne réinitialise aucune progression.

Séparer **Retirer le culte** et **Retirer le PNJ**. Le retrait du culte supprime sa ligne dans `cults` après traitement des relations, sans appeler `NpcAdminService::softRetire()`. Le personnage conserve sa fiche et sa position. Le retrait du PNJ exige de traiter d’abord son éventuel culte. Tester ces deux parcours séparément.

## 4. Temenos et guerre des Altars

Dans **Foi → Cultes**, la liste conserve la position du Dieu, le Temenos attribué et un aperçu non cliquable de la couleur du culte avec son code hexadécimal. À côté de **Consulter**, le lien **Paramétrer** ouvre une page dédiée au culte.

- **Couleur du culte** reprend le sélecteur de couleur de fond des Races. Accepter toute couleur au format `#RRGGBB` et afficher son code pendant la sélection. La couleur s’applique aux prochains messages du Dieu dans le Chœur.
- **Temenos du culte** permet de rechercher un bâtiment par nom, matricule ou plan. Afficher les coordonnées et proposer les Temenos disponibles ainsi que le Temenos actuel. Choisir « Non attribué » pour détacher celui-ci. Refuser les chantiers, bâtiments retirés ou détruits, doublons et affectations incompatibles.

**Enregistrer** applique les deux réglages ensemble et revient sur la page du culte. **Annuler** ramène à la liste sans enregistrer.

Chaque Temenos est un bâtiment dédié dès sa création. Un Altar ordinaire ne peut jamais être sélectionné. Vérifier côté serveur que le bâtiment est un Temenos et garantir en base une seule affectation par Dieu et par bâtiment. Verrouiller les affectations lors d’un remplacement. Une désaffectation supprime uniquement le lien avec le Dieu. Le bâtiment conserve ses protections et pourra être attribué à nouveau. Tant qu’il est sans Dieu, il ne propose pas **Vénérer**.

Dans le moteur d'actions, conserver le ciblage d'une structure et la distance au bâtiment, y compris pour les bâtiments à plusieurs cases. Remplacer la condition de race `altar` de `venerer` par « Temenos attribué et Dieu inconnu ». Appliquer cette condition au rendu et à l'exécution. Empêcher également la consécration ou la réaffectation du Temenos via les éditeurs ordinaires.

Pour les dégâts, intercepter la protection avant le calcul dans `LifeLossOutcomeInstruction`. Le moteur impose actuellement un minimum de 1 et ajoute la démolition en dernier. Un simple bonus de défense serait insuffisant. Produire **0 dégât** avec le seul détail **Indestructible** à la place du calcul « F vs E ». Enregistrer zéro perte de vie, y compris pour les effets dépendant des dégâts. Couvrir les pertes indirectes de PV, les effets d'équipement, les suppressions de jeu et la destruction finale. Conserver les coûts normaux d'une attaque tentée. Vérifier que la cible ne devient pas une source illimitée d'XP.

Ne jamais inscrire un Temenos dans `entity_decay` et exclure les Temenos des traitements de `StructureDecayService`. Dans `AltarControlService`, partager le filtre entre décompte, plans contestés, attribution d'un plan et victoire. Appliquer le même filtre aux détails administratifs et invalider les caches du classement et de la carte.

## 5. Actions, classement et récompenses

Brancher les trois actions existantes sur un service d'affinité commun. `action.php` transmet déjà les choix du joueur à `ConditionObject`. Passer le Dieu choisi comme paramètre distinct de la cible physique. Une prière reste ciblée sur soi, la consécration sur l'Altar, la vénération sur le Temenos.

- **Prier** résout le Dieu explicitement choisi ou, en l'absence de choix, le favori. Refuser un choix explicite invalide sans le remplacer silencieusement. Réutiliser les contrôles du catalogue, le tirage des PF et les journaux. Appliquer toutes les variations de la prière ensemble.
- **Consacrer** attribue automatiquement l’Altar au Dieu favori. Afficher « Consacrer à Hermès » uniquement si le favori est connu et atteint le seuil. Aucun sélecteur ni remplacement par une autre divinité. Revalider le favori, l’affinité, la neutralité de l’Altar et les coûts côté serveur. Un changement de favori ultérieur ne modifie pas les Altars déjà consacrés.
- **Chant divin** utilise le favori sur la carte et le Dieu du portrait dans le Panthéon. Dans les deux cas, vérifier l’affinité actuelle avec cette divinité avant de débiter les ressources et d’appliquer le chant (section 8).
- **Détruire** prend le Dieu de l'Altar avant `BuildingService::vanish()` dans le parcours de `PlayerService::processStructureDestruction()`. Appliquer le malus une fois au responsable après destruction effective. Si le Dieu est inconnu, retenir ce malus jusqu'à la découverte. Aucune pénalité pour une attaque non létale, un Altar neutre, l'usure ou le retrait administratif.
- **Récompenses** — Conserver un seul culte vainqueur par mois et les règles de saison, d’activité et d’égalité. Au moment de la distribution, vérifier que chaque bénéficiaire a au moins **150 points d’affinité actuelle** avec le Dieu vainqueur, même s’il n’est pas son favori. Conserver l'historique et la protection contre une double distribution de `FaithRewardDistributionService`.

Isoler les effets religieux dans une même transaction par geste, sans modifier la règle générale du moteur sur les coûts des tentatives. Verrouiller le personnage et les cibles concernées, vérifier les rejouages et interdire toute écriture en simulation. Actualiser les droits du Chœur dans la transaction qui change l'affinité.

### Gain d’affinité lors d’une consécration

Comparer le contrôle de **l’ensemble du plan** juste avant et juste après la consécration de l’Altar. Comme dans `AltarControlService`, compter une seule fois chaque Dieu auquel au moins un Altar du plan est consacré. Les Altars neutres et les Temenos n’interviennent pas.

| Avant la consécration | Après la consécration | Gain auprès du Dieu choisi |
|---|---|---:|
| Plan libre | Le Dieu choisi conquiert le plan | +50 |
| Plan contrôlé par un autre Dieu | Le plan devient contesté entre les deux Dieux | +50 |
| Plan déjà contrôlé par le Dieu choisi | Le même Dieu garde le contrôle | 0 |
| Plan déjà contesté | Le plan reste contesté, même si un nouveau Dieu s’y implante | 0 |

L’absence de gain n’empêche pas la consécration. Par défaut, elle exige une affinité au moins nulle avec le favori et coûte **1 PA et 50 PF**. Consacrer plusieurs Altars sur la même case ou ailleurs sur le même plan ne rapporte donc rien de plus tant que le contrôle reste inchangé. Si la destruction ultérieure d’un Altar adverse donne le contrôle au Dieu choisi, aucune consécration passée ne rapporte de bonus rétroactif.

Dans la même transaction, verrouiller le plan avant de lire son état, attribuer l’Altar puis recalculer le contrôle. Appliquer une seule fois le gain configuré, dans la limite du plafond, si la consécration a provoqué la conquête ou la contestation. Sans changement de contrôle, conserver l’affinité et son record. Indiquer au joueur le gain réel ou le motif de son absence, par exemple « Altar consacré. Le plan était déjà contesté, votre affinité reste inchangée. »

### Classement de la Foi des Dieux

Classer les **Dieux les plus vénérés** par **affinité positive cumulée** décroissante. Pour chaque Dieu, additionner les affinités actuelles strictement positives des personnages actifs présents sur les plans de la saison. La colonne **Fidèles** compte ces mêmes personnages. Une affinité nulle ou négative ne contribue ni au total ni à l’effectif.

Chaque joueur contribue intégralement à chaque Dieu concerné, quels que soient son favori et sa réserve de PF. Avec +200, +100 et −50 auprès de trois Dieux, il apporte respectivement 200, 100 et 0 points, même avec 0 PF.

Le **Fidèle parmi les fidèles** est le personnage qui possède la plus haute affinité avec ce Dieu. À égalité, retenir le premier nom dans l’ordre alphabétique, puis le plus petit matricule si les noms sont équivalents.

Le classement et la distribution mensuelle retiennent les cultes ayant au moins un Altar consacré sur un plan de la saison et au moins un fidèle éligible. La victoire mensuelle reste déterminée par le nombre de plans contrôlés. Une égalité en tête sur ce critère ne donne aucun vainqueur, même si les affinités cumulées diffèrent.

### Ordre des ex æquo dans les classements

Afficher les ex æquo par ordre alphabétique du nom affiché, avec la même collation que `Player::get_player_list()` (`ORDER BY p.name`). Les classements Général, Fortunes et Réputation conservent déjà cet ordre lors du tri par score. Appliquer la même règle aux joueurs d’une même place du podium Bourrins, aux cultes à égalité d’affinité positive cumulée, au choix du meilleur fidèle affiché et aux théologiens. Ne recourir au matricule croissant que si les noms sont équivalents selon cette collation.

Cette règle concerne uniquement l’affichage. Conserver les places partagées du podium Bourrins et les règles de victoire et de distribution en cas d’égalité entre cultes.

Tester sur chaque tableau deux scores identiques avec « Athéna » (matricule 42) et « Zeus » (matricule 7). Athéna doit apparaître en premier. Vérifier aussi les noms équivalents et la conservation des places partagées.

### Théologiens les plus érudits

Sur la page de classement de la Foi, afficher le titre **Théologiens les plus érudits** immédiatement sous la ligne « Temps restant avant la prochaine distribution de récompenses ». Conserver le classement des cultes et le compte à rebours à leur emplacement actuel.

- Dans `FoiView`, appeler `PlayersTableView::render()` après le compte à rebours. Reprendre la présentation, les liens vers les fiches et les colonnes habituelles des autres classements de joueurs. Ajouter à droite la colonne **Divinités découvertes**, uniquement pour ce tableau.
- Compter les Dieux distincts de chaque joueur dans `player_gods` par une requête groupée, en joignant `cults` sur `god_id`. Une découverte compte même si l’affinité est nulle ou négative. Le favori, les PF et les prières répétées ne changent pas le total. Exclure les variations en attente. Afficher uniquement le nombre, sans dévoiler les noms des Dieux découverts.
- Reprendre les critères d’éligibilité des classements de joueurs. Par défaut, afficher les joueurs ayant au moins une découverte, par nombre de découvertes décroissant puis par nom croissant à égalité. Si la liste est vide, afficher « Aucun joueur n’a encore découvert de divinité. »
- Garder le compte à rebours hors du cache HTML. Actualiser le tableau après une découverte, la reprise des affiliations ou le retrait d’un culte. Ce classement informatif ne modifie ni la victoire territoriale ni les récompenses.
- Tester l’ordre des blocs, la liste vide et le cas d’un joueur ayant découvert trois Dieux dont un à affinité négative. Vérifier qu’une seconde vénération laisse son total à trois et que le retrait d’un de ces cultes le ramène à deux.

## 6. Chœur divin

Un salon par Dieu, accessible depuis sa carte. Une vue légère propose les derniers messages autorisés, une saisie et une actualisation incrémentale tant que le salon est ouvert. Ne pas utiliser les messages publics du forum, qui portent des informations d'auteur.

### Qui peut voir quoi ?

Définir la présence par l'éligibilité, y compris hors connexion. Le seuil atteint ouvre automatiquement une période. Une baisse sous le seuil ferme la période et coupe immédiatement la lecture et l'écriture. Une remontée ouvre une nouvelle période. Vérifier côté serveur à chaque requête le personnage actif, le culte, le droit actuel, la période au moment de l'envoi et l'âge du message. Les filtres s'appliquent avant la pagination et à toute recherche ou notification éventuelle.

| Événement | Droit du personnage après retour à 250 |
|---|---|
| Message A envoyé à 249 | Invisible |
| Passage à 250 puis message B | Visible si encore actif |
| Retour à 249 puis message C | Invisible |
| Retour à 250 puis message D | Visible si encore actif |

Utiliser une séquence interne par Chœur, incrémentée sous verrou du culte. Ouvrir ou fermer une période à la prochaine séquence sous le même verrou. Ainsi, un message et une prière dans la même seconde restent ordonnés. Verrouiller les cultes dans un ordre stable si une prière touche plusieurs seuils. Un changement administratif de seuil ouvre ou ferme les périodes au moment où il prend effet, sans donner accès au passé. Ne jamais recalculer la visibilité historique avec le seul score du jour.

À la perte d'accès, fermer la vue, effacer les messages affichés et bloquer les requêtes en cours au prochain contrôle. Éviter les caches partagés. Aucun système ne peut retirer une copie déjà lue ou enregistrée par un joueur.

### Voix et anonymat

À chaque envoi mortel, tirer indépendamment côté serveur un nom parmi 20 et un qualificatif parmi 30. Accorder le qualificatif au genre du nom pour former l’un des 600 pseudonymes possibles, par exemple « Murmure lointain », « Chant liturgique » ou « Écho vibrant ». Stocker le résultat avec le message pour que tous les lecteurs voient le même nom. Deux tirages peuvent coïncider. Aucun profil, matricule, avatar, signature stable, statut de présence ou marque « mon message ». Déterminer l’auteur côté serveur et garder son identifiant en base. Ne pas exposer cette correspondance dans les événements, les réponses réseau ou les journaux de jeu. Conserver la limitation de fréquence par personnage. L'anonymat technique ne peut empêcher une auto-identification dans le texte.

Pour une divinité écrivant dans son propre Chœur, vérifier l'identité du personnage actif côté serveur. Afficher son vrai nom et le message en gras dans la couleur configurée. Figer nom et couleur lors de l'envoi. Traiter le contenu comme du texte échappé et ignorer tout auteur, rôle ou style transmis par le navigateur.

### Archivage

Masquer les messages dès qu'ils atteignent dix jours révolus, même si la tâche planifiée est en retard. Déplacer par lots les messages expirés vers la table d'archive dans une transaction, avec clé unique et reprise après interruption. Ne supprimer de la table active que les lignes dont la copie a réussi. Aucune route joueur ne lit les archives. Un allongement de la durée ne republie pas les archives.

## 7. Révélations divines

Chaque divinité possède ses propres anecdotes. En développant son affinité, le personnage découvre progressivement l’histoire de la divinité, les rites de son culte ou ses secrets. **Toute révélation acquise est permanente.** La lecture est gratuite et ne consomme ni affinité, ni PA, ni PF.

### Mise en service

La migration du Panthéon initialise les records à partir des affinités présentes. Le catalogue est vide à l’installation. Dans **Foi → Révélations**, sélectionner le Dieu puis **Afficher**, renseigner l’anecdote et vérifier la prévisualisation. **Créer le brouillon** enregistre le récit hors diffusion. **Publier la version enregistrée** le rend accessible aux personnages dont le record atteint le seuil. Pour changer l’ordre, modifier la position. À position égale, le récit le plus ancien vient en premier.

Les illustrations sont conservées en base, hors des répertoires publics. Les formats acceptés sont JPEG, PNG et WebP, dans la limite de 2 Mo, 10 mégapixels et 4 096 pixels par côté. Le texte alternatif est obligatoire en présence d’une illustration. Une modification s’applique aussi aux lecteurs ayant déjà débloqué le récit, y compris après un retrait de la diffusion.

### Lecture dans le Panthéon

Le bouton **Révélations** sous le portrait d’une divinité connue ouvre une fenêtre intitulée « Révélations de [nom de la divinité] ». Présenter les anecdotes dans l’ordre choisi par l’administration.

- Pour chaque récit acquis, afficher sa position définie en administration suivie du titre, par exemple « 1 - Du sang pour le Dieu du Sang ». Les nouvelles positions proposées commencent à 1 et progressent de 1. Les positions déjà enregistrées sont conservées.
- Afficher les illustrations dans un cadre carré de 360 pixels de côté, réduit à la largeur disponible sur les petits écrans. Agrandir ou réduire l’image en conservant ses proportions et son contenu intégral. Permettre l’agrandissement au clavier ou au toucher.
- Sous le dernier récit acquis, afficher une seule fois « 🔒 La prochaine révélation se fera à partir de X affinité avec la divinité. » Utiliser le plus petit seuil parmi les anecdotes publiées encore verrouillées. Si aucun récit n’est acquis, afficher ce message seul. Garder secrets les titres, textes, positions, illustrations et autres seuils des récits verrouillés.
- Si tous les récits publiés sont acquis, ne rien ajouter sous le dernier. Si aucun récit n’est acquis ou publié, afficher « Aucune anecdote disponible pour cette divinité. »

Le serveur vérifie le personnage actif et ses acquisitions avant chaque lecture, y compris pour l’image et sa miniature. Conserver les illustrations dans un espace privé. Une réponse pour une anecdote verrouillée ne contient ni son contenu ni l’adresse de ses fichiers.

### Déblocage et mémoire du personnage

À la découverte d’une divinité, initialiser `max_affinity` au score réellement obtenu après application du solde en attente et des bornes. À chaque variation, conserver le maximum entre l’ancien record et le nouveau score. Une baisse du plafond administratif ne réduit pas ce record. Seules les révélations utilisent ce maximum. L’accès au Chœur et aux chants divins, les récompenses et la consécration dépendent toujours de l’affinité actuelle.

Dans la transaction qui modifie l’affinité, enregistrer toutes les anecdotes publiées dont le seuil est inférieur ou égal au record. La clé unique empêche les doubles acquisitions. Après validation, annoncer en privé les nouvelles révélations dans le résultat de l’action, en regroupant les déblocages simultanés. Lors d’un chant, chaque personnage qui débloque une ou plusieurs anecdotes reçoit une seule entrée privée dans son journal, avec le nom de la divinité. Une simulation ou une action refusée ne débloque rien.

**Exemple.** Un personnage passe de 50 à 100 en consacrant le premier Altar d’un plan libre au nom de son Dieu. Il découvre les anecdotes des seuils 75 et 100 et peut désormais lancer le chant de ce Dieu. Si son score retombe à 24, il perd l’accès au chant mais peut toujours lire les deux textes et revoir leurs illustrations. Franchir à nouveau ces seuils ne déclenche aucune notification supplémentaire.

Pour les personnages existants, initialiser le record avec l’affinité actuelle, puis attribuer les anecdotes accessibles sans envoyer de notifications en masse. Les anciens pics d’affinité ne peuvent être repris que si un historique fiable existe.

### Administration des anecdotes

Ajouter **Foi → Révélations**. Après sélection d’une divinité, permettre de créer, prévisualiser, modifier, réordonner, publier et retirer ses anecdotes. Chaque fiche comporte un titre, un texte, un seuil inclusif, une position et une illustration facultative avec texte alternatif. Valider le seuil, le format réel et la taille de l’image côté serveur. Appliquer les contrôles d’accès, la protection CSRF et la journalisation de l’administration.

À la publication ou à la baisse d’un seuil, attribuer l’anecdote aux personnages dont le record suffit déjà. Une hausse du seuil conserve les acquisitions antérieures. Pour préserver les connaissances acquises, proposer un retrait de la diffusion qui arrête les nouveaux déblocages tout en maintenant l’accès des lecteurs existants.

## 8. Chants divins

La carte et le Panthéon utilisent le même contrôle des conditions et le même lancement via `api/player/chant.php`. Les deux interfaces tiennent compte de l’instrument équipé au moment du chant.

### Choix du Dieu

Le seuil d’affinité **actuelle** s’applique séparément à chaque Dieu découvert. Il est fixé à **100 points inclus** par défaut dans **Foi → Panthéon**. Masquer le bouton dès que l’affinité passe sous ce seuil.

- **Page principale** — En cliquant sur son personnage, le joueur voit **Chant divin de [nom du Dieu favori]** à côté de **Prier** si son favori est éligible. Le bouton sélectionne automatiquement ce Dieu, sans ouvrir de liste. En l’absence de favori ou si son affinité est insuffisante, masquer le bouton même si un autre Dieu est éligible.
- **Panthéon** — Afficher **Chant divin** sous chaque portrait éligible, y compris celui du favori. Le bouton sélectionne le Dieu du portrait et laisse l’étoile du favori en place.

Un clic lance le chant. En cas de refus, une fenêtre explique la raison. En cas de réussite, afficher « Réussite ! » en bleu et le log du chant dans une fenêtre. Le fond bleu suit la même règle que pour les autres actions dans l’onglet « Évènements » uniquement. Chanter consomme les ressources du personnage et applique le chant du Dieu choisi au groupe. L’accès au Chœur n’est pas requis.

### Affinité après le chant

Calculer toutes les intensités avec les affinités **avant** le chant. Dans la même transaction que les coûts et les effets, appliquer une seule fois les variations suivantes, indépendamment du nombre d’actions dépensées et de la durée du chant.

- Le chanteur gagne **+5** avec la divinité chantée et perd **2 points** avec chaque autre divinité connue. Il reçoit son propre effet, mais son gain total reste de +5.
- Chaque autre personnage touché gagne **+1** avec la divinité chantée, sans variation avec les autres. Cette règle vaut pour un chant bénéfique ou maléfique, y compris à intensité zéro et lors du remplacement d’un chant.
- Si le destinataire ne connaît pas la divinité, cumuler le gain dans `pending_god_penalties`. Aucun portrait, droit ou classement de découverte ne s’ouvre avant la première vénération. Deux chants reçus puis une découverte donnent +7 par défaut. Avec une destruction d’Altar en plus, le score initial est −68. Solder la ligne une seule fois.
- Les trois variations se règlent dans **Foi → Panthéon** avec les clés `pantheon_chant_gain`, `pantheon_chant_others` et `pantheon_chant_received`. Respecter les bornes et l’affinité divine fixe, actualiser les records, les révélations, les accès au Chœur et le classement de Foi. Rafraîchir les jauges et les boutons après le chant.
- Un refus, une simulation ou un envoi en double n’accorde aucune variation supplémentaire.

### Portée

La zone de type **Circulaire** couvre un **carré centré sur le chanteur**, diagonales et quatre coins compris. La portée se mesure sur le même plan et au même niveau. Une case est à portée si les écarts horizontal et vertical avec le chanteur sont chacun inférieurs ou égaux au rayon.

| Équipement | Rayon | Zone couverte | Total |
|---|---:|---|---:|
| Sans Cornemuse | 1 case | 3 × 3, soit le chanteur et les 8 cases voisines | 9 cases |
| Avec Cornemuse | 2 cases | 5 × 5, soit le chanteur et les 24 cases voisines | 25 cases |

Au lancement, appliquer le chant au chanteur et à tous les personnages présents dans la zone. Seul le chanteur doit remplir la condition d’affinité. Un personnage ne reçoit l’effet qu’une fois par chant, même s’il occupe plusieurs cases. Les bâtiments et les objets sont exclus.

### Coût et puissance

Le journal indique « [Personnage] a chanté le chant divin de [Divinité]. » Les détails contiennent une ligne par bénéficiaire, chanteur compris, avec le nom du chant, son icône, l’intensité reçue, le nom du bénéficiaire et la durée en tours. Après les effets, indiquer les dépenses réelles en A, Mvt et PF, en omettant les coûts nuls, puis le gain d’expérience. Seul le chanteur gagne de l’expérience. Il lit « Vous avez dépensé » et « Vous gagnez » dans les détails. Les témoins lisent le nom du chanteur suivi de « a dépensé » ou « gagne ». Le mode **Linéaire** se règle dans Catalogues → Compétences → Défauts par type → Chant divin → Expérience. Par défaut, il accorde **1 XP + 1 XP par A réellement dépensée**. À partir de 1 A, le gain correspond à la base non nulle plus le gain par action multiplié par les A dépensées. À 0 A, seule la base nulle s’applique (0 XP par défaut). Le chant exige toujours au moins 1 A. Ni l’intensité du chant ni le nombre de bénéficiaires ne modifient ce gain. Un refus ou une simulation ne rapporte aucun XP.

| Élément | Règle de base |
|---|---|
| Mouvement | 4 Mvt par chant, ou 0 avec une Phorminx |
| Actions | Toutes les A restantes du chanteur, avec au moins 1 A pour lancer le chant |
| Foi | 10 PF par A réellement dépensée (5 avec un Carnyx), prélevés une seule fois dans la réserve commune |
| Intensité de base | Nombre d’A réellement dépensées, augmenté de 1 avec un Aulos |

Si les ressources ne suffisent pas à payer le chant entier, indiquer ce qui manque et refuser le lancement sans débit ni effet. Sans Carnyx, avec 3 A et 29 PF, le joueur ne peut pas réduire son chant à 2 A. Le nombre de bénéficiaires ne change jamais le coût.

**Minimum obligatoire de 1 A réelle.** Vérifier les A disponibles avant tout bonus d’instrument, dans les deux interfaces et côté serveur. À 0 A, refuser le chant même avec un Aulos, sans débit et sans remplacer un effet existant. Un chant valide coûte au minimum 10 PF, ou 5 PF avec un Carnyx.

### Paramétrage dans Foi → Cultes → Paramétrer

La section **Chant divin** contient uniquement trois champs, suivis du bloc **Effets du chant**.

| Champ | Règle | Exemple pour Khorne |
|---|---|---|
| Nature du chant | Bénéfique ou maléfique | Bénéfique |
| Durée en tours | Entier positif ou nul, 0 par défaut | 0 |
| Description | Texte de l’infobulle | La fureur divine décuple vos coups. |

Dans **Effets du chant**, permettre d’ajouter ou de retirer plusieurs lignes. Chaque ligne associe un modificateur du moteur à une valeur décimale signée par point d’intensité. Après multiplication, arrondir la valeur absolue à l’entier inférieur avant d’appliquer le signe. Ainsi, −0,5 Mvt à l’intensité 3 donne −1 Mvt. Par exemple, +1 aux dégâts infligés donne +4 à l’intensité 4. Toutes les lignes appartiennent à un seul effet. Les signes définissent les bonus ou malus, la nature du chant détermine uniquement l’ajustement d’intensité lié à l’affinité. Générer le nom et les icônes automatiquement. Ne pas ajouter de case d’activation.

### Intensité individuelle

**Intensité reçue = A réellement dépensées + bonus de l’Aulos + ajustement d’affinité.**

Utiliser l’affinité actuelle de chaque personnage avec le Dieu chanté, chanteur compris. Le seuil d’accès au chant ne concerne que le chanteur. Une fois le chant appliqué, une variation d’affinité ne recalcule pas l’intensité.

| Affinité du personnage | Chant bénéfique | Chant maléfique |
|---|---:|---:|
| Positive | +1 | −1 |
| Nulle ou Dieu inconnu | 0 | 0 |
| Négative | −1 | +1 |

Pour 3 A sans instrument, les intensités respectives sont 4, 3 et 2 pour un chant bénéfique, puis 2, 3 et 4 pour un chant maléfique.

### Remplacement, durée et Purge

Un personnage porte **un seul chant**. Le nouveau remplace intégralement le précédent, même si le Dieu est identique, la nature opposée, l’intensité plus faible ou la durée plus courte. Les autres effets du personnage restent en place.

**Une intensité reçue de 0 est valide.** Avec 1 A et un ajustement de −1, le personnage reçoit le nouveau chant à 0. Il remplace l’ancien, reste visible et compte pour les passifs qui dénombrent les effets. Tous ses modificateurs valent zéro. Tester la présence de l’effet indépendamment de sa valeur.

Une durée de 0 maintient le chant jusqu’au prochain tour du personnage affecté. Chaque unité supplémentaire le prolonge d’un tour. La Cymbale ajoute un tour, y compris à une durée initiale de 0.

**Purge** réduit l’intensité du chant bénéfique ou maléfique et tous ses modificateurs, sans changer sa durée. Comme pour les effets usuels, une Purge de puissance positive supprime le chant si l’intensité résultante est inférieure ou égale à 0. Elle retire donc aussi un chant reçu à 0.

### Présentation et intégration

- L’action **Chant divin** utilise `gi-lorc-lyre`. Tous les effets **Chant ([nom de la divinité])** utilisent `fai-s-music`.
- Au survol du nom ou de l’icône, afficher uniquement le nom, l’intensité courante entre parenthèses et la description. Exemple exact pour Khorne — « Chant (Khorne) (4) : La fureur divine décuple vos coups. »
- Au clic sur le personnage, afficher la durée restante en tours dans le détail des effets, selon la présentation habituelle.
- Lier chaque culte à une définition dans `effects` identifiée par le matricule stable du Dieu. Conserver la nature et la durée de base dans `cults`, l’intensité et la durée restantes dans `players_effects`.
- Confier la zone, les coûts, les instruments et le calcul individuel à `DivineChantService`. Dans la transaction d’application, remplacer l’ancien chant avant d’inscrire le nouveau, sans conserver la plus forte intensité. Réutiliser le moteur de combat, les passifs, l’expiration et Purge.

### Instruments équipables

Les objets de type **Instrument** occupent l’emplacement unique « instrument » et ne comptent pas dans la limite des trois objets d’équipement. Équiper un instrument remplace le précédent. Les bonus du même instrument se cumulent. Un instrument brisé ne procure aucun bonus. Le chant fonctionne sans instrument. Seuls les instruments équipés par le chanteur modifient l’action. Un instrument rangé dans l’inventaire ou porté par un bénéficiaire n’apporte aucun bonus.

Dans la fiche d’un objet de type Instrument, la section « Bonus de chant divin » permet de cocher plusieurs bonus. Si aucune case n’est cochée, l’instrument ne procure aucun bonus. Chaque bonus apparaît avec les caractéristiques de l’objet et s’applique une seule fois. Le moteur vérifie à nouveau la sélection au lancement du chant.

| Instrument par défaut | Modification du chant |
|---|---|
| Phorminx | Supprime le coût en mouvement. Le chant est possible avec 0 Mvt. |
| Aulos | Ajoute 1 A au calcul de la puissance. Le nombre d’A dépensées et le coût en PF restent inchangés. |
| Cornemuse | Porte le rayon à 2 cases. Le chant couvre les 25 cases du carré de 5 × 5, y compris les quatre coins. |
| Cymbale | Prolonge de 1 tour les effets qui ont une durée limitée en tours. Les effets instantanés ou permanents restent inchangés. |
| Carnyx | Divise le coût en PF par deux. Avec 3 A, le chant coûte 15 PF au lieu de 30. |

**Exemple avec un Aulos.** Avec 3 A, 6 Mvt et 35 PF, le chanteur dépense 3 A, 4 Mvt et 30 PF. Il lui reste 0 A, 2 Mvt et 5 PF. L’intensité de base est de **4** avec l’Aulos et de **3** sans instrument, avant l’ajustement propre à chaque personnage.

### Exécution et vérifications

1. Calculer l’aperçu et le résultat à partir des mêmes règles. À l’exécution, vérifier côté serveur le personnage actif, le Dieu, l’affinité, l’équipement, la position et les ressources. Pour la carte, relire le favori et refuser le lancement s’il a changé. Pour le Panthéon, vérifier le Dieu explicitement choisi et refuser un choix invalide sans le remplacer par le favori. Si le coût change entre le contrôle et le lancement, refuser le débit et indiquer le nouveau coût.
2. Mémoriser les A disponibles avant la dépense. Dans une même transaction, vérifier les débits réels et appliquer le chant une seule fois par bénéficiaire. Un double envoi ne doit produire qu’un chant. La simulation ne modifie ni les soldes ni les effets.
3. Avec le seuil par défaut, placer le favori à 99 et un autre Dieu à 100. Vérifier que le bouton est absent sur la carte et présent uniquement sous le portrait du second Dieu. Chanter pour celui-ci conserve le favori. À 100 pour le favori, la carte propose son chant et le Panthéon propose les deux. Si l’affinité redescend à 99 entre l’aperçu et le lancement, refuser le chant sans débit.
4. Vérifier le refus à 0 A, y compris avec un Aulos, les limites de 3 et 4 Mvt, les soldes de 29 et 30 PF pour 3 A et le lancement sans voisin.
5. Vérifier que le chant couvre exactement 9 cases sans Cornemuse et 25 avec la Cornemuse. Inclure les quatre coins à 2 cases sur chaque axe et exclure toute case à 3 cases sur un seul axe ou à un autre niveau. Comparer les coûts et les effets avant et après équipement de chaque instrument.
6. Vérifier les deux natures pour les quatre situations d’affinité (positive, nulle, négative et Dieu inconnu), avec et sans Aulos. Contrôler le coût minimal de 1 A et 10 PF, ou 5 PF avec le Carnyx.
7. Remplacer un chant puissant par un chant à 0, vérifier le décompte des passifs et l’absence de modificateurs actifs. Tester le remplacement entre Dieux et pour un même Dieu, la durée de 0 avec et sans Cymbale, puis Purge de 4 à 3, de 1 à 0 et sur un chant déjà à 0.
8. Vérifier le formulaire à trois champs et plusieurs modificateurs, les deux icônes, l’infobulle après Purge et la durée dans la fiche du personnage.

## 9. Ordre de livraison et critères de recette

| Lot | Livraison | Critère de sortie |
|---|---|---|
| 1 | Catalogue des cultes, migration des affiliations, services et paramètres super-admin | Reprise rejouable, listes cohérentes entre administration, éditeurs et classement, aucun PF perdu, aucun Altar transformé automatiquement |
| 2 | Couleurs, sélection manuelle des Temenos et protection | Refuser un Altar ordinaire. Vérifier qu’après remplacement, seul le nouveau Temenos permet de découvrir le Dieu. Dégâts nuls, détail correct, aucune usure ou influence territoriale du Temenos |
| 3 | Panthéon, favori, découverte, prière et affinités | Les deux entrées de prière choisissent le bon Dieu et ne débitent qu'une fois. Vénérer deux fois ne rapporte rien de plus. Modifier le seuil du chant en administration et vérifier sa valeur dans les règles du joueur et la visibilité des boutons |
| 4 | Consécration, destruction, classements de la Foi et des théologiens, distribution | Tester la consécration à 49/50 et la distribution à 149/150. Vérifier les quatre cas de contrôle du plan, les seuils modifiés, le plafonnement et l’absence de double comptage ou de double attribution. Vérifier l’ordre alphabétique des ex æquo sur chaque tableau et la position des découvertes sous le compte à rebours |
| 5 | Chœur, périodes, anonymat et archivage | Vérifier 249/250, sorties et retours, changements de seuil, accès direct interdit, couleur divine, messages simultanés et expiration exacte |
| 6 | Révélations, illustrations et reprise des records | Vérifier le seuil exact, plusieurs déblocages en une action, la conservation après baisse, les changements de seuil et le refus d’accès direct au texte et aux images verrouillés |
| 7 | Chants divins, effets de zone et instruments | Vérifier le favori sur la carte, le choix par portrait dans le Panthéon, l’accès à 99/100 points puis après modification du seuil, les débits, la puissance par nombre d’A, les bénéficiaires et les modificateurs d’équipement |
| 8 | Recette de bout en bout et bascule | Vérifier sur une copie de saison, poser les Temenos, contrôler les écarts puis activer ensemble les nouvelles règles |

Déployer d'abord les données et les outils d'administration. Préparer les Temenos avant de retirer l'ancienne vénération. Dès la première possibilité de franchir le seuil du Chœur, enregistrer les périodes, même si l'interface du salon est livrée ensuite. Pour une activation groupée, initialiser les périodes des personnages déjà éligibles avant le premier message.

Prévoir PHPUnit pour les règles et les bornes, tests MariaDB pour les transactions et les migrations, Cypress pour les parcours joueur, Dieu et super-admin. Tester les refus par requête directe et le mode simulation. Si deux personnages consacrent simultanément deux Altars distincts au même Dieu sur un plan libre, seul celui qui conquiert le plan reçoit le gain. Vérifier aussi qu’un troisième Dieu sur un plan déjà contesté ne rapporte aucun point. Lancer `make phpstan` et `make test`, puis comparer les actions avant/après sur la base de test. Vérifier les versions des assets joueur et `ADMIN_ASSET_VERSION` pour l'administration.

Avant bascule, sauvegarder les données, tester une restauration et préparer la désactivation des nouvelles écritures. En cas d'incident, conserver les relations multiples et les messages. Ne pas tenter de les réduire automatiquement à un ancien `godId`.

### Répartition des modifications

| Zone | Points d'intégration existants | Ajouts proposés |
|---|---|---|
| Interface joueur | `src/View/MenuView.php`, `src/View/InfosSheetView.php`, `src/View/Observe/EntityCardView.php` | `pantheon.php`, `PantheonView`, enregistrement du favori via `api/player/` |
| Actions | `action.php`, `ConditionObject`, `RequiresGodAffiliationCondition`, `SetGodOutcomeInstruction`, `PlayerOutcomeInstruction` | `PantheonService`, `AffinityService`, conditions de Temenos et d'affinité, migration ciblée des définitions d'actions |
| Bâtiments | `LifeLossOutcomeInstruction`, `StructureDecayService`, `PlayerService`, `BuildingService`, `AltarControlService` | `TemenosService` partagé par les éditeurs, le combat et les lectures de carte |
| Administration | `admin/cults.php`, `admin/cults-save.php`, `CultAdminService`, `PlayerOptionsService`, `admin/layout.php`, `AdminMenuAccessService` | `admin/pantheon.php`, `admin/pantheon-save.php`, `PantheonSettingsService`, `CultService` |
| Classement | `src/View/Classement/FoiView.php`, `PlayersTableView`, `FaithRewardDistributionService` | Calcul commun des affinités positives et du meilleur fidèle et décompte distinct des découvertes par joueur |
| Chœur | Personnage actif via `PlayerFactory::active()`, tâches de `scripts/crons/` | `ChoirService`, `ChoirAccessService`, vue, routes de lecture et d'envoi dans `api/player/`, tâche d'archivage |
| Révélations | `PantheonService`, `PantheonView`, `js/pantheon.js`, `AdminMenuAccessService` | Service de déblocage, fenêtre de lecture, administration des anecdotes et accès contrôlé aux illustrations |
| Chants divins | `EntityCardView`, `PantheonView`, `DivineChantService`, `PoolSpendService`, `PlayerEffectService` | Action sur soi, seuil d’affinité, calcul commun des coûts et des bonus, zone Circulaire et objets de type Instrument |

## 10. Arbitrages proposés avant développement

1. Les anciens fidèles commencent à 50. Avec les seuils par défaut, une consécration qui conquiert ou conteste le plan peut les amener directement à 100 et débloquer le chant divin.
2. Conserver les coûts existants de consécration. Avec +5 au départ, la consécration est déjà possible. À +2 par prière, 23 prières donnent 51 d'affinité. Si la consécration permet de conquérir ou de contester le plan, son bonus de +50 porte l’affinité à 101 et ouvre le chant divin. Il faut encore 25 prières au même Dieu pour atteindre 151 et franchir le seuil des récompenses, en l’absence d’autres variations. Si le contrôle ne change pas, l’affinité reste à 51. Surveiller les cycles de construction et destruction entre complices.
3. Limiter le −1 de prière aux autres Dieux connus. Appliquer le −75 de destruction même avant la rencontre pour éviter de favoriser les personnages qui ignorent volontairement un culte. Après une destruction suivie de la première vénération, le score affiché serait −70. Expliquer les deux variations au joueur lors de la découverte.
4. Assimiler « assister » au fait d'avoir le droit de lire au moment de l'envoi. Au retour, restituer uniquement les messages encore actifs des périodes autorisées.
5. Vérifier le rythme de progression. Avec les valeurs initiales et trois Dieux connus, un cycle d'une prière par Dieu laisse les trois scores inchangés hors plafonnement. Avec quatre Dieux, chaque score perd un point sur un cycle complet. C'est un choix de spécialisation fort. Si le jeu doit encourager plusieurs cultes de haut niveau, tester une perte limitée à un autre Dieu ou moins fréquente avant d'ajouter de nouvelles sources de gains.
