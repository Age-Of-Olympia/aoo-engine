# Rendu du plateau : ce qu'on referait en partant de zéro

Ce document décrit la cible du rendu du plateau et les étapes pour y aller
sans tout réécrire d'un coup. Il part des mesures faites sur les Enfers en
décembre 2026.

## Mesures

Chrome sans GPU, plateau du joueur à l'arrêt, animations au réglage
« fluide ». Les chiffres absolus sont gonflés par le rendu logiciel ; seules
les comparaisons comptent.

| Niveau | HTML | Images | CPU | Chargement |
|---|---|---|---|---|
| Phlégéthon (z 0) | 321 Ko | 778 | 124 % | 1,8 s |
| Tartare (z 1) | 641 Ko | 3 809 | 365 % | 7,1 s |
| Champs Élysées (z 2) | 1 025 Ko | 6 645 | 351 % | 15,5 s |

Sur le Tartare et les Champs, le thread principal du navigateur est occupé
à 90 % en permanence, quel que soit le réglage des animations.

Les causes, par ordre de poids :

1. La projection des niveaux inférieurs dessine une image par case, dont
   500 images animées (lave, feu) : le navigateur redessine chacune de ces
   cases à chaque image.
2. L'eau (`eau.webp`, WebP animé) passe au-dessus de la projection floutée :
   chaque image de l'eau force à redessiner le flou en dessous. Le réglage
   des animations n'a aucun effet sur un GIF ou un WebP animé.
3. Le décor qui se répète (sol, ciel, grille) prend une balise par case.

La MR de correction (`perf/projection-legere`) traite ces trois points :
images fixes dans la projection, calque à part pour l'eau, motifs répétés
au lieu d'une image par case. Champs : 33 % de CPU, 2 s de chargement,
439 Ko de HTML. Tartare : 22 %, 1,7 s, 274 Ko.

## Ce qui empêche d'aller plus loin

- **Les positions dépendent du joueur.** Le serveur place chaque case par
  rapport au personnage. Un pas décale l'origine : toutes les balises
  changent de coordonnées, et le serveur renvoie tout le plateau.
- **Une partie du calcul porte sur tout le plateau** : bords des éléments
  (qui dépendent des voisins), calques animés regroupés par image, masques
  de la projection. Ajouter une rangée de cases oblige à tout recalculer.
- **Le client n'a pas de modèle du plateau.** `js/hud.js` recopie des
  balises SVG d'un rendu à l'autre (par id ou par image), sans savoir ce
  que contient une case.
- **Rien ne mesure le coût du plateau.** La projection a doublé le poids
  des pages sans qu'aucun test ne le signale.

## Méthode : un second plateau, à côté de l'existant

Le plateau actuel reste en place et reste le plateau par défaut. Le nouveau
se construit à côté, sans modifier `Classes/View.php` ni `js/hud.js`, et
devient le plateau standard quand il couvre tout ce que fait l'ancien.

- **Un module à part** : `Module::BoardV2`, coupé par défaut, activable par
  serveur puis par joueur. Experimental l'active en premier.
- **Un code serveur neuf**, dans `src/Board/`, écrit en PHP 8.4 : classes
  `readonly` pour les données (case, entité, plateau, différence), enums
  pour les couches, types partout, aucune dépendance à `Classes\View`. Le
  code lit la base avec DBAL, une requête par couche, limitée au champ de
  vision. Il ne produit que des données : le dessin se fait côté client.
- **Un point d'entrée JSON** dans `api/board/` : l'état du plateau en
  coordonnées du monde, puis les différences après un pas ou une action.
  La réponse est compressée à la main, comme celle de `go.php`.
- **Un client neuf** dans `js/board/` : modules ES, sans jQuery ni variable
  globale. Il garde le modèle du plateau et le dessine.
- **Des tests dès le début** : PHPUnit sur la lecture du plateau et le
  calcul des différences, budget de performance sur les deux plateaux.

## Étapes

Chaque étape apporte un gain seule et prépare la suivante.

### 1. Budget de performance dans la CI

Un script Puppeteer charge trois plateaux de référence (surface dense,
niveaux superposés, pire cas connu) et échoue au-delà d'un seuil : nombre
de nœuds, poids du HTML, CPU à l'arrêt. Il mesure l'ancien et le nouveau
plateau : avec ce budget, la CI aurait refusé la MR de la projection.

### 2. Lecture du plateau en données

`src/Board/` lit le champ de vision et renvoie cases et entités en
coordonnées du monde, par couche. `api/board/` sert ces données. Aucun
affichage encore : les tests comparent ces données à ce qu'affiche
l'ancien plateau sur les mêmes cases.

### 3. Premier dessin, en SVG

`js/board/` dessine ces données en SVG : coordonnées du monde, déplacement
par la `viewBox`, décor par zones (motifs), niveaux inférieurs en images
fixes. Tout ce qui bouge passe par des calques CSS que le réglage des
animations contrôle ; aucun GIF ni WebP animé dans le décor.

### 4. Différences

Après un pas ou une action, le serveur n'envoie que les changements :
rangée de cases qui entre dans le champ de vision, entités qui bougent,
apparaissent ou disparaissent. Les clics, le tutoriel et les tests Cypress
passent par le modèle du client, et non plus par les balises SVG.

### 5. Bascule

Quand le nouveau plateau couvre tout l'ancien (actions, tutoriel, éditeur
Tiled, téléphone), il devient le plateau par défaut, puis l'ancien code
disparaît.

## Où on en est (fin décembre 2026)

Le nouveau plateau existe à côté de l'ancien, sur `plateau.php`, derrière
le module `board_v2`. Les joueurs qui ont le module passent de l'un à
l'autre par le bouton « Nouveau plateau » du bandeau du haut ; le jeu reste
sur l'ancien plateau par défaut. Les MR forment une pile, de !1702 à !1741.

Ce que sont devenues les étapes :

- **Étape 1** : pas encore de budget dans la CI. Les scripts de
  `scripts/testing/board-compare/` comparent les deux plateaux (pixels,
  vitesse, qualité du code) et `cypress/e2e/new-board.cy.js` ouvre la page
  du nouveau plateau chaque nuit.
- **Étapes 2 et 3** : faites. Le serveur envoie les données du plateau
  groupées par image (6 Ko compressés après un pas, contre 281 Ko de page
  pour l'ancien plateau) ; le client dessine en SVG et anime l'eau, la lave
  et le feu par des calques que règle la cadence choisie par le joueur.
  Avec imagick, le serveur découpe les GIF et WebP animés en bandes
  d'images fixes.
- **Étape 4** : abandonnée pour l'instant. Une fois les données groupées,
  un plateau entier pèse 6 Ko compressés : envoyer seulement les
  changements ne gagnerait presque rien.
- **Étape 5** : le nouveau plateau reprend le HUD entier, les panneaux,
  la projection, la ligne de tir, le tutoriel et les outils d'admin.
  Ses pages ne diffèrent de celles du jeu que sur 0,3 % des pixels sur
  ordinateur et 0,6 % sur téléphone.

Mesures, Chrome sans GPU, animations actives, personnage immobile :

| Carte | Ancien plateau | Nouveau plateau |
|---|---|---|
| Surface des Enfers (lave, feu) | 180 % de CPU | 89 % |
| Arcadia (eau, tempête de sable) | 111 % | 77 % |
| Tartare (rien d'animé) | 6 % | 6 % |

Qualité du code : aucune fonction du nouveau plateau ne dépasse une
complexité de 16 côté PHP et de 13 côté JavaScript (157 et 31 pour
l'ancien). jQuery et les variables globales ne restent que dans
`js/board/legacy-bridge.js`.

Ce qui reste :

- Les écrans du jeu ouverts dans le panneau (inventaire, caractéristiques,
  forum, marchands…) arrivent encore en HTML, avec leurs scripts jQuery,
  par `legacy-bridge.js`. Décision : ils peuvent rester derrière ce pont
  au moment de la bascule, puis seront reconstruits un par un, les plus
  utilisés d'abord.
- Le tutoriel vise encore le balisage de l'ancien plateau ; le nouveau
  ajoute ces repères pendant un tutoriel (`tutorial-hooks.js`). Après la
  bascule, une migration donnera aux étapes les sélecteurs du nouveau
  plateau.
- L'éditeur Tiled dessine toujours l'ancien plateau.

Une piste mesurée et écartée : sortir les calques animés du SVG du plateau
dans une feuille séparée. Le gain mesuré (un tiers de CPU en moins) venait
de calques posés au-dessus de tout le plateau ; dès que les personnages et
la grille repassent au-dessus de l'eau, comme il le faut, le navigateur
recompose cette couche à chaque image de l'animation et le gain disparaît.

## Plus tard : changer de moteur de rendu

Avec le modèle client en place, le moteur de rendu devient remplaçable.
La piste retenue : PixiJS (WebGL), écrit en TypeScript et construit avec
Vite. Les cartes passent en tilemaps (un appel de dessin par couche), l'eau
et la lave en shaders, les niveaux inférieurs en textures calculées une
fois. Le serveur PHP ne change pas : les règles du jeu restent côté
serveur.

Le HUD et les panneaux restent en HTML.

## Questions ouvertes

- Quels seuils pour le budget de l'étape 1 ?
- L'éditeur Tiled de l'admin dessine aussi le plateau : le migrer avant la
  bascule ou après ?

Tranché : le module s'active par joueur (`board_v2`), et les testeurs
choisissent leur plateau avec le bouton du bandeau du haut.
