# Comparer deux versions du jeu

Deux commandes à lancer depuis l'hôte, avec les conteneurs du devcontainer démarrés.

## `compare-versions.sh`

```bash
scripts/testing/compare-versions/compare-versions.sh 4.3.65 origin/staging
scripts/testing/compare-versions/compare-versions.sh 4.3.65 origin/staging '^(melee|dard)$'
```

Avant une mise en production, partir d'une copie de la base de production :

```bash
SOURCE_DB=aoo4_prod_s3 scripts/testing/compare-versions/compare-versions.sh 4.3.70 origin/staging
```

La base locale n'a ni les mêmes actions ni tout à fait les mêmes colonnes. Le script s'arrête si une migration échoue.

Le script joue toutes les actions du catalogue sur les deux versions, puis compare les messages affichés. Il faut compter une dizaine de minutes pour tout le catalogue.

- **Simulateur** : toutes les actions, dix fois chacune.
- **En jeu** : toutes les actions qui visent un personnage, dix fois chacune, par `action.php`.

Le rapport liste les messages présents dans une seule des deux versions, les actions qui ne fonctionnent plus et les plantages. Le code de sortie est 1 s'il y a une différence.

À savoir :

- Le script remplace les nombres par `#` avant de comparer. Il ne détecte donc pas une erreur dans un calcul de dégâts : c'est le rôle des tests PHPUnit.
- Un message rare (coup critique, effet peu probable) peut apparaître dans une seule des deux versions par hasard, surtout avec un filtre. Relancer pour vérifier.
- Le script ne joue pas les actions sur un objet, une case ou un bâtiment : construire, fabriquer, fouiller, réparer...
- Les deux versions utilisent le dossier `vendor/` du dépôt principal. Ne pas comparer deux versions dont `composer.lock` diffère.

## `throwaway-copy.sh`

```bash
scripts/testing/compare-versions/throwaway-copy.sh up origin/staging   # copie de la base et lancement du jeu
scripts/testing/compare-versions/throwaway-copy.sh use 4.3.65          # même base, autre version du code
scripts/testing/compare-versions/throwaway-copy.sh down                # arrêt et suppression
```

Cette commande lance n'importe quelle version du jeu sur une copie jetable de la base locale, et affiche son adresse. Tout y est permis : la base `aoo4` n'est jamais modifiée. Les comptes et les mots de passe sont ceux de la base locale.

Variables possibles : `PORT` (9100), `SOURCE_DB` (`aoo4`), `WEB_CONTAINER` et `DB_CONTAINER`.
