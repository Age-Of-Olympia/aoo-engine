# Comparer l'ancien et le nouveau plateau

Le nouveau plateau doit avoir le même rendu que l'actuel. Ces deux scripts le
vérifient : ils photographient les deux plateaux sur la même case, à un pixel
par unité SVG, et comparent les images pixel par pixel.

À lancer depuis l'hôte, avec Puppeteer installé (`npm install` à la racine du
dépôt, ou `NODE_PATH` vers le `node_modules` d'un autre checkout) et un
serveur local qui sert le jeu, le module « Nouveau plateau » activé pour le
personnage.

## Une case

```bash
node board-compare.cjs <cookie AOO_LOCAL> /tmp/board-compare/ici [http://localhost:8126]
```

Le script écrit trois images (`-old.png`, `-new.png`, `-diff.png`, où les
écarts ressortent en rouge) et une ligne JSON :

- `diffPct` : la part des pixels qui diffèrent ;
- `worstCells` : les cases les plus touchées, en colonne,ligne depuis le coin
  haut gauche, avec leur part de pixels différents ;
- `shift` : le décalage, au plus 2 pixels, que le script retire avant de
  comparer (les deux captures tombent parfois un pixel à côté) ;
- `nodes` : le nombre de nœuds SVG de chaque plateau.

Les coins du cadre du HUD et les lignes de grille à un demi-pixel près
ressortent toujours un peu : en dessous de 2 %, l'écart ne vient en général
que de là.

## Plusieurs cases

```bash
./scenarios.sh <base> <id du personnage> <cookie> tartare:enfers:13:8:1 ville:arcadia:0:0:0
```

Le script pose le personnage sur chaque case par SQL, compare, puis le
remet à sa place, même en cas d'erreur. Il modifie la base : seulement sur
une base locale.

## La qualité du code

```bash
scripts/testing/board-compare/board-quality.sh origin/experimental
```

Le script compare le code de l'ancien plateau, tel qu'il est sur la
référence donnée, avec celui du nouveau plateau dans la copie de travail :
nombre de lignes, longueur des fonctions, complexité cyclomatique (nombre
de décisions par fonction), et les traces du code hérité : `echo` de HTML,
SQL construit par concaténation, lectures directes de `$_POST`, `$_GET` ou
`$_SESSION`, appels jQuery, variables globales sur `window`. Le PHP passe
dans le conteneur web (`WEB_CONTAINER`, `PHP-AOO4-Local` par défaut).

Tant que le nouveau plateau n'a pas tout ce que fait l'ancien, comparez
les mesures par fonction : les totaux ne se comparent pas encore.
