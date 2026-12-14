# Icônes de capacités

Appliquer la migration `Version20261214130000` avant utilisation. Le référentiel officiel/personnel propose le sélecteur partagé dans Général > Iconographie. Une modification sans `iconId` préserve l'association ; `null` la retire. Les icônes s'affichent dans les capacités du portail, À mon tour et les capacités de la fiche MJ.

## Préparer un lot BG3

Placer les images PNG/WebP/JPEG (2 Mo, 1024 pixels maximum) et leur manifeste dans un dossier hors Git, accessible au conteneur backend. Utiliser uniquement des associations vérifiées avec les slugs exacts du catalogue D&D 2014 : pas de rapprochement flou ni d'assimilation automatique de variantes BG3.

```json
[
  {"featureSlug": "action-surge", "file": "Action_Surge.png", "sha256": "empreinte-sha256-du-fichier-sur-64-caracteres"}
]
```

```sh
php bin/console app:icons:import-features /chemin/hors-git/manifest.json
php bin/console app:icons:import-features /chemin/hors-git/manifest.json --apply
```

La première commande simule sans écrire. La seconde valide tout le manifeste avant import, réutilise les empreintes existantes et n'associe que les capacités officielles sans icône. Les associations manuelles existantes restent prioritaires, y compris en cas d'édition concurrente. Le fichier source est conservé. Les images sont stockées par le service existant dans `backend/var/media/icons`, hors Git ; sauvegarder ce répertoire avec la base.

La préparation de l'import est livrée. Aucun lot BG3 n'est téléchargé ou importé par cette modification ; les associations réelles nécessitent un manifeste vérifié et les fichiers correspondants.
