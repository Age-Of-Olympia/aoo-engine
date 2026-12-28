# Postes, territoires de Faction et conquête des Altars

Proposition pour Age of Olympia sur `feature/postes` au commit `961b872e`, à coordonner avec le document `docs/plan-pantheon.md` de `feature/update-divinites` au commit `490d6ec9`. Les valeurs de test et les choix signalés comme proposés restent à arbitrer. Ce document prépare la mise à jour. Il ne modifie aucune règle en jeu.

**Principe retenu pour l’étude** — La Faction choisit où construire. Les murs, les ressources et le relief dessinent la zone. Le type de Poste définit les surfaces admissibles. La distance entre les deux cases les plus proches de deux territoires détermine si les deux implantations peuvent coexister.

[Essayer la propagation et l’espacement sur une grille interactive](postes-simulation.html) en ouvrant le fichier HTML dans un navigateur avec `postes-simulation.js` dans le même dossier. Les exemples sont indépendants de la carte et de la base de jeu.

**Essai rapide.** Dans « Influence », choisir « Enceinte fermée », puis « Poser le Poste ». Passer à « Tous les murs retirés ». Les 49 cases restent acquises. Cliquer sur « Détruire le Poste » pour revenir à l’aperçu d’une nouvelle pose, désormais refusée. Dans « Proximité », régler A sur 4 et B sur 6. Déplacer le curseur « Entre les murs » de 5 à 6 pour voir le seuil d’acceptation.

## 1. Parcours du joueur

Le monde de campagne forme un seul grand plan. Un personnage traverse une frontière à pied, reste visible selon les règles de vue et peut être poursuivi. Franchir une frontière ne déplace personne, ne charge pas un autre plan et ne coupe pas un combat.

1. Un membre habilité de la Faction choisit **Construire → Postes**. Chaque modèle indique son emprise, ses matériaux, son travail de construction, sa surface minimale et maximale, son espacement et ses avantages.
2. Il choisit l’emplacement exact sur le plateau. **Prévisualiser** affiche le bâtiment, l’intérieur, les obstacles inclus et les éventuelles ouvertures. Un second tracé en pointillés montre la distance minimale à conserver. Il ne donne aucun droit sur le terrain voisin.
3. Le joueur peut, si le modèle le permet, désigner une entrée. Le serveur recalcule et présente le résultat. Pour le Poste avancé de test, le refus peut indiquer « 92 cases atteintes, maximum 91. Vérifiez la fermeture de votre enceinte. » En terrain ouvert, le calcul s’arrête à la première case excédentaire.
4. Si le projet convient, **Fonder le Poste** confirme le modèle, la Faction, la surface, le coût et le travail. Refaire les vérifications côté serveur avant toute dépense. Un changement depuis l’aperçu impose une nouvelle confirmation si le tracé ou le coût change.
5. Le chantier réserve les cases. À l’achèvement, le territoire devient actif. En observant une case, on peut lire par exemple « Poste avancé de la Passe · Faction des Myrmidons · 63 cases · Culte d’Athéna ». Hors territoire, afficher « Terre libre ».

**Information visible.** Le calcul utilise le vrai terrain. Limiter la prévisualisation aux projets au contact, pour les bâtisseurs autorisés. Masquer les cases inexplorées, l’identité et les coordonnées des Postes inconnus. Un conflit hors de vue donne un refus générique. Limiter la fréquence des aperçus et éviter de révéler la carte par sondages successifs.

## 2. Types de Postes et administration

Proposition de configuration pour essayer les trois profils. Les nombres sont des hypothèses d’équilibrage. Le coefficient de coût aide à comparer les recettes, il ne crée pas une nouvelle monnaie.

| Modèle | Emprise d’essai | Surface min. à max. | Cases libres exigées | Coût relatif | Avantage à étudier |
|---|---|---:|---:|---:|---|
| Poste d’éclaireur | 1 × 1 | 25 à 49 | 3 | ×1 | Améliorer la portée de vue du Poste |
| Poste avancé | 1 × 2 | 49 à 91 | 4 | ×2 | Donner accès à un dépôt de ravitaillement |
| Poste majeur | 2 × 2 | 81 à 225 | 6 | ×5 | Accélérer les réparations des ouvrages de la Faction dans la zone |

Les premières recettes peuvent rester sans avantage spécial pour mesurer la valeur du terrain seul. Les plages se chevauchent volontairement. Une enceinte de 9 × 9 offre le choix entre un Poste avancé et un Poste majeur.

Dans l’éditeur des types de bâtiments, ajouter une section **Poste de Faction**. L’activation ouvre les réglages de surface, d’espacement, de nombre d’entrées et des éventuels avantages. Réutiliser les recettes, les PV, les formes et le travail par case déjà disponibles. Créer un quatrième modèle doit être possible depuis l’administration.

- Vérifier que le minimum est positif, inférieur ou égal au maximum, et que l’emprise réelle tient dans le maximum. Imposer des plafonds techniques mesurés pour la surface et l’espacement.
- Ajouter aux droits de rang de Faction la possibilité de fonder un Poste. Refuser les Postes sans Faction. La Faction demeure propriétaire si le bâtisseur meurt, quitte son groupe ou change de camp.
- Conserver les réglages de la fondation sur chaque Poste. Modifier le catalogue s’applique aux nouvelles poses. Les réglages des Postes déjà fondés restent inchangés.
- Donner aux animateurs une vue de diagnostic avec contour, origine des obstacles, entrées, conflits et motifs de refus. Aucun tracé manuel de frontières n’est nécessaire.

## 3. Délimiter une enceinte

### Quelles cases compter ?

Travailler sur les coordonnées entières d’un même plan et d’un même niveau `z`. Pour le lancement, proposer de réserver la conquête au niveau de surface. Une cave ou une passerelle ne crée ainsi aucun droit sur les cases du dessus ou du dessous.

Utiliser **les huit voisins**, diagonales comprises, comme pour la distance de déplacement sur un niveau. Le jeu possède déjà le parcours à huit voisins de `TouchingCells`. Ses groupes portent sur un ensemble connu à l’avance. Ici la zone se découvre progressivement, il faut donc pouvoir interrompre le parcours sans charger le monde.

| Case rencontrée | Compte dans la surface | Propage vers ses voisins |
|---|---|---|
| Toute case occupée par le Poste, même bloquante | Oui, une fois | Oui, comme point de départ |
| Sol libre, route, décor franchissable | Oui | Oui |
| Mur, ressource ou autre structure fixe bloquant le passage | Oui | Non |
| Case de matière pleine reconnue par le terrain | Oui | Non |
| Entrée reconnue pour la délimitation | Oui | Non |
| Personnage, PNJ, monture incarnée ou futur passif bloquant | Aucun effet sur le calcul | Selon le terrain sous le personnage |
| Case déjà comptée | Aucun second décompte | Aucune seconde exploration |

Un personnage sur un mur ne rend pas le mur traversable. Une ressource de plusieurs cases bloque uniquement par ses cases réellement bloquantes. Un bâtiment rencontré est traité case par case. Seule l’emprise du Poste fondateur est incluse en bloc. Un obstacle de deux cases d’épaisseur n’ajoute donc pas automatiquement sa face extérieure.

Prendre comme base `TileOccupancyService::permanentlyBlocked()`, les rôles de `EntityCellService` et `SolidGroundService::solidAmong()`. Écarter explicitement les objets déplaçables et les blocages temporaires pour éviter de tracer une frontière avec des caisses. Ignorer la visibilité, le vol et les permissions du bâtisseur. Une case qui arrête seulement les projectiles reste ouverte. Distinguer une coordonnée absente de la table `coords` du bord réel du monde. Sur le sol par défaut, l’absence de ligne ne constitue jamais un mur. Proposer le refus si la propagation sort de la zone jouable.

### Parcours borné

```text
territoire ← ensemble des cases de l’emprise projetée
file ← toutes ces cases
tant que la file contient une case
    retirer la plus ancienne case
    pour chacun de ses huit voisins
        ignorer les coordonnées déjà comptées
        refuser si le voisin est hors du monde jouable
        ajouter le voisin au territoire
        refuser dès que la surface dépasse le maximum
        si le voisin n’est ni un obstacle ni une entrée reconnue
            ajouter le voisin à la file
refuser si la surface est inférieure au minimum
contrôler les entrées, le chevauchement et l’espacement
```

Marquer une case dès sa découverte. L’épuisement de la file prouve que le contour est fermé. **Atteindre exactement le maximum ne suffit pas** tant qu’une case reste à vérifier. Découper arbitrairement à la limite permettrait de revendiquer une plaine ouverte en fonction de l’ordre des voisins.

Exemple avec un Poste de deux cases, cinq rangées de sol et une muraille d’une case d’épaisseur.

```text
#######      ###o###      ##..###      .######
#.....#      #.....#      #.....#      #.....#
#.....#      #.....#      #.....#      #.....#
#..P..#      #..P..#      #..P..#      #..P..#
#..P..#      #..P..#      #..P..#      #..P..#
#.....#      #.....#      #.....#      #.....#
#######      #######      #######      #######
Fermé        Entrée       Ouverture    Coin ouvert
```

`#` représente un obstacle, `P` le Poste, `.` le sol et `o` une entrée désignée. Les deux premières enceintes couvrent 49 cases si l’entrée est autorisée. La première compte 24 obstacles, 23 cases de sol et 2 cases de Poste. Les deux dernières fuient, y compris par la diagonale du coin supérieur gauche.

## 4. Autoriser une muraille discontinue

| Variante | Intérêt | Risque ou coût |
|---|---|---|
| Enceinte entièrement fermée | Règle facile à vérifier, bonne référence de test | Nécessite une porte ou un autre moyen d’accès |
| **Une entrée désignée d’une case** | Passage praticable et frontière prévisible | Le joueur doit indiquer l’entrée dans l’aperçu |
| Fermer automatiquement les trous d’une case | Aucun clic supplémentaire | Ferme aussi des passages naturels et permet des murs en pointillés sans limite |
| Porte construite qui arrête uniquement l’influence | Lisible, assiégeable et intégrée aux recettes | Demande un type de bâtiment ou une propriété supplémentaire |
| Quatre voisins au lieu de huit | Deux obstacles en diagonale peuvent contenir la zone | Une ouverture droite fuit toujours et le joueur peut franchir certains coins déclarés fermés |

**Proposition initiale.** Autoriser **zéro ou une entrée désignée** par enceinte. Accepter une case libre avec deux obstacles fixes consécutifs de chaque côté sur un même axe horizontal ou vertical, par exemple `##o##`. La vérifier sur le terrain réel, sans utiliser une autre entrée comme appui. L’entrée doit être atteinte par le parcours, avec une face intérieure et une face extérieure opposées. Refuser une ouverture dans un coin, deux cases consécutives, une case du Poste ou une séparation qui rejoint le même intérieur par l’autre côté.

L’entrée reste libre pour le mouvement, la vue et les projectiles. La Faction choisit entre accessibilité et sécurité. Pour tolérer davantage de trous, augmenter le nombre d’entrées par modèle en gardant les mêmes vérifications. Une variante pour les grandes enceintes serait une entrée supplémentaire par tranche de longueur de mur continu, avec un plafond. Éviter de récompenser les contours artificiellement dentelés.

## 5. Espacer les territoires sans parcourir le monde

### Mesurer de bord à bord

Proposer une bande de **G cases neutres** entre deux territoires, toutes Factions confondues. Retenir la plus grande des deux exigences pour que l’ordre de pose ne donne aucun avantage. Les murs, les coins et l’entrée font partie du territoire. La bande neutre reste accessible et constructible selon les règles ordinaires, mais ne peut pas être revendiquée.

Pour toute paire de cases `a` et `b`, utiliser la distance de Chebyshev du plateau, `max(|ax − bx|, |ay − by|)`. Le minimum de cette distance entre les deux ensembles doit être **strictement supérieur à G**. Un chevauchement donne 0, un simple contact même en diagonale donne 1. Les bandes neutres peuvent se recouvrir, leurs largeurs ne s’additionnent pas.

```text
G = 3      AAA..BBB     refus, deux cases libres
           AAA...BBB    accord, trois cases libres
```

Deux rectangles de 5 × 17 peuvent abriter deux Postes avancés éloignés de 14 cases sur l’axe horizontal. Si les rectangles ont le même mur, leur distance minimale vaut 0. Si leurs murs se jouxtent, elle vaut 1. Dans les deux cas, la pose échoue. Avec quatre rangées vides, elle réussit. Ajouter un Poste majeur exige six rangées vides face à un Poste avancé, quel que soit le premier construit.

| Solution | Avantage | Limite |
|---|---|---|
| Comparer les Postes | Très simple | Contournable avec les rectangles alternés |
| Comparer les rectangles englobants | Bon filtre pour éliminer les territoires éloignés | Refuse à tort des formes en L ou en U |
| **Comparer les cases par couronnes** | Exact sur les formes irrégulières, aucun mur partagé | Nécessite un index des territoires et un espacement plafonné |
| Imposer aussi une distance maximale au Poste | Freine les tentacules et les longs couloirs | Pénalise aussi les forts de vallée, à garder en réserve |

### Calcul proposé

1. Pendant le remplissage, charger le relief, les obstacles et les appartenances par petits blocs, par exemple 16 × 16, uniquement à mesure des besoins. Garder les blocs en mémoire pour la durée du calcul. Lire les coordonnées existantes sans créer de lignes pour le vide. Ne jamais lancer une requête par voisin.
2. Refuser toute intersection. Un territoire existant ne doit jamais servir de mur virtuel pour terminer une enceinte ouverte.
3. Partir simultanément de toutes les cases candidates à distance 0. Explorer autour d’elles par couronnes à huit voisins. Les obstacles ne freinent pas cette seconde exploration. Chaque coordonnée est visitée une seule fois à sa plus petite distance.
4. Si une case appartient à un autre Poste actif ou réservé, refuser dès que sa distance est inférieure ou égale à `max(G candidat, G voisin)`. Sinon poursuivre jusqu’au plus grand espacement applicable, **anciens réglages encore actifs compris**. Une seule limite technique commune, par exemple 8 en test, simplifie la borne.
5. Pour chaque bloc, lire les appartenances par index et les réglages des Postes rencontrés en lot. On peut ignorer d’emblée les blocs sans territoire. Les rectangles englobants servent à filtrer les voisins possibles sans décider seuls d’un refus.

Pour une enceinte de 15 × 15 et un plafond de 6, le second parcours couvre au plus 27 × 27, soit 729 coordonnées dont 504 nouvelles. La première propagation examine au plus huit voisins par case dépilée. Avec une limite de 225 cases, une fuite s’arrête à la 226ᵉ case découverte. Une forme étirée a une couronne plus grande qu’un carré. La borne prudente pour le second parcours est `surface × (2 × plafond + 1)²`, avant dédoublonnage. Mesurer les lectures SQL, le temps et la mémoire sur les formes extrêmes avant de fixer les plafonds. Ces nombres décrivent le travail algorithmique, pas une mesure de latence.

**Vérification de la règle.** Un essai en mémoire a comparé les couronnes à toutes les paires de cases sur 1 000 couples de formes irrégulières connexes, y compris avec chevauchement et coordonnées négatives. Pour chacun, les 81 couples de réglages de 0 à 8 ont donné les mêmes décisions, soit 81 000 comparaisons concordantes. Cette vérification porte sur la géométrie seule. Il reste à chronométrer les accès aux données du plateau.

**Alternative si les aperçus deviennent fréquents.** Enregistrer à la fondation, pour chaque Poste, ses couronnes jusqu’au plafond avec la distance exacte. La pose ne consulte alors que les cases candidates. Une case neutre peut relever des couronnes de plusieurs Postes, il faut toutes les conserver. Cette variante coûte davantage en stockage et en mises à jour. Commencer par les couronnes calculées à la demande.

## 6. Frontières persistantes

**Règle validée.** Le tracé se fixe à la pose du Poste. Seule la destruction du Poste fait disparaître son territoire. La muraille sert à délimiter le terrain lors de la fondation, puis à défendre physiquement le bâtiment.

| Évènement | Conséquence |
|---|---|
| Chantier ouvert, si le modèle demande du travail | Réserver le tracé calculé à la pose. La réservation ne rapporte aucun avantage ni point de conquête. |
| Chantier terminé | Activer le tracé réservé sans recalculer la fermeture. Pour une construction instantanée, activer dès la pose. |
| Chantier annulé ou réservation expirée | Libérer la réservation du projet inachevé. Aucun territoire actif ne peut expirer. |
| Mur détruit, ressource épuisée, entrée élargie ou nouvelle construction | Conserver exactement les mêmes cases, leur surface, l’espacement, les avantages et le score. Les déplacements et les tirs suivent le terrain actuel. |
| Destruction du Poste | Libérer immédiatement ses cases et sa contrainte de proximité, retirer ses avantages, réévaluer les Altars concernés et conserver l’historique. |

Aucun état de brèche, contrôle périodique des murs, délai de réparation ou mécanisme de suspension. Même si la Faction démonte toute la muraille, le territoire demeure. Pour changer le tracé, il faut détruire le Poste et en fonder un autre sur le terrain du moment. Une modification du catalogue ne redessine jamais les territoires en place.

Une frontière ne bloque à elle seule ni les joueurs étrangers ni les tirs. Empêcher la suppression d’une Faction de libérer indirectement ses territoires. La gestion de ses Postes encore debout reste à définir.

Pour éviter la réservation abusive, limiter les chantiers simultanés par Faction, exiger un premier engagement de matériaux et prévoir une échéance absolue. Un simple coup de marteau ne doit pas prolonger indéfiniment une réservation.

## 7. Guerre des Altars et classement

**Règle validée.** La Faction possède le territoire grâce au Poste. Les Altars déterminent seuls son contrôle religieux. La Faction peut accueillir un culte différent de celui de ses membres. Une consécration ne change jamais le propriétaire territorial et l’identité de la Faction ne départage jamais les Dieux.

Un culte peut négocier avec les Factions pour implanter ses Altars ou créer sa propre Faction et fonder ses Postes. Ces accords relèvent des joueurs. Aucun rattachement automatique entre Faction et culte, ni système de traité obligatoire à développer.

Par exemple, les Myrmidons peuvent posséder un territoire de 49 cases contrôlé religieusement par Athéna. Si un Altar d’Arès y est consacré, la zone devient contestée entre les deux Dieux. Les Myrmidons conservent leurs 49 cases.

Reprendre la règle de contrôle par divinités distinctes à l’échelle du territoire. Compter une fois chaque Altar consacré et construit. Pour un Altar sur plusieurs cases, proposer d’exiger que toute son emprise appartienne au même territoire actif.

| Situation | Contrôle divin proposé |
|---|---|
| Aucune consécration valide | Libre |
| Un seul Dieu, même avec plusieurs Altars | Contrôlé par ce Dieu |
| Plusieurs Dieux | Contesté, aucun point pour les Dieux |
| Altar hors territoire | Sans effet sur la conquête, reste présent dans le monde |
| Temenos | Toujours exclu du calcul |

**Éviter le gain au découpage.** Je recommande de classer les Factions par surface active et les Dieux par surface sous contrôle exclusif. Deux territoires de 49 cases valent ensemble 98 points, un territoire de 100 cases en vaut 100. Le nombre de territoires reste visible comme statistique. Si la surface des murs devient trop rentable, comparer en simulation la surface totale à la surface intérieure utile en excluant les obstacles de bordure, sans changer les bornes de construction.

Autres options à arbitrer avant la saison :

- **Un point par territoire** conserve l’intuition des anciens plans. Même avec l’espacement, les petits Postes restent favorisés. Leur réserver un rôle d’observation sans score divin serait alors envisageable.
- **Points fixes par modèle** donne plus de valeur stratégique aux Postes majeurs. Vérifier le rapport points, surface minimale, espacement et coût avant de fixer les coefficients.
- **Surface × temps de contrôle** récompense une occupation durable et limite les conquêtes opportunistes juste avant le versement mensuel. Cumuler sur les changements d’état, sans relire toutes les cases chaque minute.

Pour une première version, conserver le calendrier et la règle d’égalité des récompenses de la branche livrée. Partager le même calcul entre le plateau, la carte, les classements, l’administration et le versement. Sur la branche Panthéon, conserver le gain d’affinité uniquement si la consécration elle-même fait basculer le territoire vers la contestation ou la conquête. Une fondation ou la reconstruction d’un Poste autour des mêmes Altars ne doit jamais distribuer ce gain.

## 8. Intégration dans le projet

### Données envisagées

| Ensemble proposé | Contenu et contraintes |
|---|---|
| `post_types` | Lien unique avec un type de bâtiment existant, bornes, espacement, entrées autorisées, avantages. |
| `post_territories` | Un territoire courant par bâtiment, saison, plan, niveau, état, surface, paramètres à la pose, révision, échéances. Lire la Faction depuis le bâtiment. |
| `post_territory_cells` | Une ligne par case attribuée ou réservée, territoire, plan, niveau, x, y, rôle. Unicité spatiale par saison, index par territoire et par bloc. |
| `post_territory_events` | Réservation, fondation et destruction du Poste, avec auteur et date. Sert aussi au calcul temporel éventuel. |

La table des cases conserve uniquement les revendications en cours. Les bornes d’un bloc se calculent avec la division entière **arrondie vers le bas**, y compris aux coordonnées négatives. Garder l’emprise physique dans `entity_cells`. Y écrire l’ensemble du territoire transformerait le bâtiment en obstacle géant et fausserait les distances de combat.

### Branchements et cohérence

- **Construction** — Utiliser `BuildSiteCondition` pour la validation, `PlaceStructureOutcomeInstruction` et `BuildingService::place()` pour la pose, `ConstructionSiteService::advance()` pour l’activation. Les placements administratifs et les constructions instantanées passent par la même validation. Le service de calcul reçoit l’emprise projetée avant création de l’entité.
- **Concurrence** — L’aperçu ne réserve rien. À la confirmation, sérialiser les fondations par saison, plan et niveau avec une ligne de verrou dédiée. Refaire le contrôle sous verrou, vérifier la version du terrain lu et écrire ensemble bâtiment, dépense et réservation. Une contrainte d’unicité seule ne protège pas deux bandes neutres. Pour un terrain modifié en parallèle, vérifier les révisions des blocs lus sous verrou avant validation. Un refus ne débite rien. Le moteur actuel applique des coûts après les effets, ce chemin doit faire l’objet d’un test de rollback.
- **Cycle de vie** — Libérer les cases uniquement à la destruction effective du Poste dans `BuildingService`. Le crochet `BuildingLifecycleInterface::fell()` ne couvre que la destruction en jeu. Interdire de déplacer un Poste via la conduite ordinaire d’un bâtiment. Les outils administratifs doivent empêcher le déplacement ou le retrait direct d’un Poste actif et passer par la destruction pour le supprimer.
- **Lecture** — Interroger les cases visibles en une requête groupée. Utiliser la couleur de Faction, un contour et un symbole de culte distinct. Invalider les zones modifiées du plateau, la minicarte et les classements. À la marche, une lecture d’appartenance suffit. Aucun remplissage à chaque pas.
- **Altars** — Extraire de `AltarControlService` une règle commune de contrôle par zone. Adapter `FaithRewardDistributionService`, `CultAdminService`, `FoiView`, `MinimapView` et `load_map.php`. Conserver le filtre de saison et les contrôles d’éligibilité des personnages séparés du découpage territorial. Revoir aussi la consécration et les protections du Temenos lors de la fusion avec le Panthéon.
- **Déploiement** — Regrouper les ajouts SQL dans une migration combinée dédiée aux Postes. Prévoir un mode d’observation qui calcule le nouveau classement sans accorder de récompenses. Une seule règle doit distribuer les récompenses pour une période donnée.

## 9. Passer au grand plan

1. Inventorier les anciens plans de campagne, leurs niveaux, les sorties et les téléporteurs, les refuges, les réapparitions, les ressources, les bâtiments et les Altars. Distinguer les plans techniques, le tutoriel et les Enfers. Leur maintien est une décision indépendante.
2. Pour une nouvelle saison, privilégier une carte continue préparée dans Tiled. Si l’existant est repris, définir une transformation de coordonnées par ancien plan et contrôler les collisions d’emprises, les entités sans destination et les références aux anciennes coordonnées. Générer un rapport à blanc avant bascule.
3. Retirer les transitions entre anciennes régions de campagne, y compris les déclencheurs `scripts/map/triggers/tp.php` concernés et les destinations d’actions qui recréeraient ces raccourcis. Contrôler les chemins de poursuite, les obstacles, la vue et les sorties de secours. Ne pas supprimer globalement le moteur de plans.
4. Ne jamais activer le contrôle divin par plan sur la carte fusionnée. Préparer les premières enceintes ou annoncer une phase de fondation sans récompense. Comparer les classements à blanc et décider du sort des Altars hors zone.
5. Sauvegarder carte, liens et classements avant bascule. Conserver la correspondance des coordonnées et prévoir un retour à la sauvegarde cohérente en cas de défaut bloquant. Tester le retour avant l’ouverture de la saison.

## 10. Ordre de livraison et vérifications

| Étape | Résultat attendu avant de continuer |
|---|---|
| 1. Calcul indépendant | Une enceinte 7 × 7 donne 49 cases, même avec un Poste de deux cases et des personnages sur le trajet. Un coin absent fuit. Les deux bornes sont inclusives. |
| 2. Entrée et espacement | Une entrée droite autorisée passe. Deux trous, un coin vide et une muraille en pointillés échouent. Deux rectangles à Postes éloignés ne partagent jamais leur mur. Tester aussi les diagonales, un U, les valeurs asymétriques et les coordonnées négatives. |
| 3. Adaptation au terrain | Comparer les résultats avec les rôles réels des murs, des ressources, des décors, des sols pleins et des objets déplaçables. Un personnage avec un futur passif bloquant ne change rien. |
| 4. Administration et aperçu | Créer un modèle sans code. Vérifier le rendu mobile, les informations cachées, l’absence d’écriture lors de l’aperçu et le motif de chaque refus. |
| 5. Construction et destruction | Deux poses concurrentes trop proches donnent une seule réservation et une seule dépense. Démonter tous les murs après la pose. Vérifier la conservation exacte des cases et du score, puis leur libération à la destruction du Poste. |
| 6. Carte et conquête | Deux territoires du même plan peuvent appartenir à deux Dieux différents. Un second Dieu ne conteste que son territoire. Le contrôle religieux ne change pas la Faction propriétaire. |
| 7. Essai de saison | Mesurer les requêtes et les délais sur plaine ouverte, corridor, forteresse dense et poses simultanées. Vérifier poursuite continue, classement mensuel, sauvegarde et retour arrière. |

## 11. Arbitrages proposés avant développement

| Décision à valider | Proposition de départ |
|---|---|
| Les diagonales laissent-elles sortir l’influence ? | Oui, huit voisins et coins fermés. |
| Quelle ouverture tolérer ? | Une entrée droite d’une case désignée à la pose. |
| Que sépare la restriction de proximité ? | Les deux territoires complets, avec le plus grand espacement des deux types, même Faction comprise. |
| Qui peut posséder un Poste ? | Une Faction via ses rangs habilités. Ni possession personnelle ni capture directe en première version. |
| Comment gagner la conquête ? | Surface active pour les Factions, surface sous contrôle exclusif pour les Dieux. |
| Que deviennent les terres libres ? | Constructibles selon les règles ordinaires, sans score territorial ou divin. |
| Quels paramètres restent à chiffrer ? | Recettes, surfaces, espacement, avantages, délai de réservation, plafond de chantiers. |
