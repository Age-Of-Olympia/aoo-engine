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

## Cible, avec la pile actuelle

Chaque étape apporte un gain seule et prépare la suivante.

### 1. Budget de performance dans la CI

Un script Puppeteer charge trois plateaux de référence (surface dense,
niveaux superposés, pire cas connu) et échoue au-delà d'un seuil : nombre
de nœuds, poids du HTML, CPU à l'arrêt. Avec ce budget, la CI aurait refusé
la MR de la projection.

### 2. Coordonnées du monde et caméra

Le serveur place les cases en coordonnées du monde et le plateau se déplace
en changeant la `viewBox` du SVG. Un pas devient une translation, que le
CSS peut animer.

### 3. Décor par zones

- Le sol du niveau du joueur passe aux motifs, comme la projection.
- Le serveur dessine chaque niveau inférieur une fois, en image, par zone ;
  il met l'image en cache et la refait quand la carte change.
- Plus de GIF ni de WebP animé dans le décor : tout ce qui bouge passe par
  les calques CSS d'`AnimatedLayersView`, que le réglage des animations
  contrôle.

### 4. Modèle côté client et différences

Le serveur envoie des données en coordonnées du monde
(`{cases, entités}`), puis seulement les changements : rangée de cases qui
entre dans le champ de vision, entités qui bougent, apparaissent ou
disparaissent. Un module JS gère ce modèle et dessine le plateau. Les clics,
le tutoriel et les tests Cypress passent par ce modèle, et non plus par
les balises SVG.

## Plus tard : changer de moteur de rendu

Une fois le modèle client en place (étape 4), le moteur de rendu devient
remplaçable. La piste retenue : PixiJS (WebGL), écrit en TypeScript et
construit avec Vite. Les cartes passent en tilemaps (un appel de dessin par
couche), l'eau et la lave en shaders, les niveaux inférieurs en textures
calculées une fois. Le serveur PHP ne change pas : les règles du jeu
restent côté serveur.

Le HUD et les panneaux restent en HTML.

## Questions ouvertes

- Quels seuils pour le budget de l'étape 1 ?
- L'étape 4 change le format de la réponse de `go.php` : faut-il garder
  l'ancien format le temps d'une version ?
- L'éditeur Tiled de l'admin dessine aussi le plateau : le migrer dans la
  même étape ou après ?
