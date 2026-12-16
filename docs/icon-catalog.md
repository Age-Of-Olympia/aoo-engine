# Catalogue d’icônes

Le sélecteur des actions, des effets, des factions et des boutons de dialogue utilise les classes du [catalogue](../src/Service/Action/IconCatalog.php). Les SVG utilisent la couleur de texte. Les PNG pixel art gardent leurs propres couleurs.

## Icônes envoyées aux joueurs

Les pages du jeu ne chargent pas les listes complètes, qui pèsent plus de 1 Mo. Chaque page contient seulement les règles CSS des icônes enregistrées en base : actions, effets, factions, tutoriels et boutons de dialogue. Une icône choisie dans l’admin apparaît donc au chargement de page suivant. Les pages d’admin avec le sélecteur gardent les listes complètes.

Si vous ajoutez une colonne d’icône en base, ajoutez-la aussi à `IconCatalog::ICON_COLUMNS`. Une icône écrite directement dans le code doit venir de RPG Awesome (`ra-*`), car les autres collections ne sont pas chargées en entier dans le jeu.

## Raven Fantasy Icons

Installez les visuels de Clockwork Raven sur chaque environnement qui les utilise, à partir de la version obtenue pour cet usage. Les fichiers installés sont exclus de Git. Les licences du code et des autres collections ne couvrent pas les visuels Raven. [Pack et conditions de Clockwork Raven](https://clockworkraven.itch.io/raven-fantasy-icons)

Pour une planche PNG transparente avec des cases de 32 × 32 pixels, lancez la commande suivante avec PHP et l’extension GD. L’identifiant d’une icône dépend de sa position dans la planche. [Importateur PNG](../scripts/assets/import-pixel-icons.php)

```sh
php scripts/assets/import-pixel-icons.php raven /chemin/planche.png 32
```

Pour des PNG individuels, regroupez la sélection dans un dossier et utilisez ce dossier comme source. Le nom de chaque fichier détermine son identifiant `rvn-*`. Le filtre Raven apparaît automatiquement après l’import.

```sh
php scripts/assets/import-pixel-icons.php raven /chemin/icônes/
```

Réutilisez les mêmes fichiers et la même disposition sur les différents environnements afin que les valeurs enregistrées restent valides.

## Mise à jour des collections incluses

Les versions et licences des sources SVG figurent dans `css/vector-icons/`. Pour régénérer les fichiers, extrayez les paquets npm officiels, puis exécutez la commande suivante. [Font Awesome Free](https://www.npmjs.com/package/@fortawesome/fontawesome-free) · [Tabler Icons](https://www.npmjs.com/package/@tabler/icons)

```sh
python3 scripts/assets/import-vector-icons.py /chemin/fontawesome-free /chemin/tabler-icons
```

La collection Shikashi utilise la planche transparente du pack officiel v2. [Shikashi’s Fantasy Icons Pack](https://shikashipx.itch.io/shikashis-fantasy-icons-pack)

```sh
php scripts/assets/import-pixel-icons.php shikashi /chemin/planche-transparente.png 32
```
