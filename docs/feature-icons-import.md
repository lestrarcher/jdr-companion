# Icônes de capacités

Appliquer la migration `Version20261214130000` avant utilisation. Le référentiel officiel/personnel propose le sélecteur partagé dans Général > Iconographie. Une modification sans `iconId` préserve l'association ; `null` la retire. Les icônes s'affichent dans les capacités du portail, À mon tour et les capacités de la fiche MJ.

## Icônes conditionnelles selon les choix actifs

Le socle backend nécessite la migration additive `Version20261215010000` (table
`feature_choice_icon`). Elle ne crée aucune option, association ou sélection.
Le paramétrage se fait par API authentifiée, sans nouvel écran d'édition :

- `GET /api/reference/features/{featureId}/choice-icons` : options existantes accessibles et associations.
- `PUT /api/reference/features/{featureId}/choice-icons` avec
  `{"optionKey":"clé-exacte-retournée-par-GET","iconId":123}` : associer une icône de la bibliothèque.
- Le même PUT avec `iconId: null` retire uniquement cette association.

Une capacité officielle nécessite `ROLE_REFERENCE_ADMIN` pour être modifiée ;
une capacité personnelle appartient au MJ connecté. Une association officielle
ne peut dépendre d'une option personnelle. Les identifiants inconnus sont rejetés.

Pour Souffle draconique, relever en production l'identifiant de la capacité et
les clés `racial-draconic-ancestry-*` retournées par GET, puis sélectionner les
icônes feu/froid/etc. dans la bibliothèque existante et enregistrer les associations
correspondantes. Aucun rapprochement par nom, import d'ascendances ou création
de données locales n'est effectué. Les associations du pilote restent à configurer
sur les données de production vérifiées.

La résolution utilise la validité runtime du moteur de choix (sélection active,
attribution et option activées, prérequis, visibilité, contexte de progression).
Priorité : conditionnelle, puis statique, puis générique. Plusieurs associations
actives avec la même icône sont compatibles ; des icônes différentes déclenchent
le repli statique/générique. Aucun état de personnage ni définition mécanique
n'est modifié. Les pools partagés avec des icônes différentes restent génériques.

Le profil fournit l'icône effective aux vues Capacités, État, À mon tour et fiche
MJ ; les ressources liées et la projection légère du dashboard MJ la reçoivent
aussi. L'icône statique du catalogue reste intacte. La migration doit être appliquée
avant de servir ces nouvelles projections. Aucun déploiement n'est effectué ici.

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
