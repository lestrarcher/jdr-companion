# Tables de babioles — JdR Companion

## Objet du lot

Deux nouvelles tables Doctrine, indépendantes du catalogue marchand :

- `starting_trinket_table` : métadonnées et résultats JSON en plages de dés,
  portées officielle, privée et campagne comme les packs existants.
- `starting_equipment_trinket_grant` : règle de choix/tirage rattachée à une
  configuration d'équipement, avec nombre de sélections et répétition autorisée.

Un résultat de babiole est un modèle narratif, pas une définition MagicItem.
À la création du personnage, l'attribution pourra utiliser le mécanisme existant
d'objet personnel (`CharacterMagicItem::custom`) avec nom et description
copiés depuis le résultat. Ce lot ne crée aucune possession ni aucune règle
d'effet magique. Les tirages effectués en mémoire ne sont pas encore des
attributions ; l'API devra enregistrer/valider la sélection côté serveur,
interdire les changements de résultat non autorisés et empêcher tout double
octroi dans la transaction de création.

Les 45 configurations d'équipement existantes ne sont pas modifiées.
La règle éventuelle d'une babiole générale à la création n'est pas ajoutée
automatiquement à tous les historiques : il faudra déterminer la priorité
entre cette règle et les octrois spécifiques.

## Initialisation

Après la migration :

    php bin/console app:seed-starting-trinkets --dry-run
    php bin/console app:seed-starting-trinkets

Attendu sur base déjà alimentée par les lots précédents : 4 tables créées,
0 complétée, 0 inchangée ; 5 règles créées, 0 inchangée.
Un second lancement conserve les 4 tables et les 5 règles.

Les métadonnées correspondent aux quatre familles : classique (PHB / Basic
Rules 2014), gothique (Curse of Strahd), horrifique (Van Richten) et féerique
(The Wild Beyond the Witchlight). Elles utilisent un d100 ; les plages peuvent
avoir une largeur différente. Les tables classique, horrifique et féerique
sont alimentées à partir des photographies fournies par le MJ, avec 100
résultats numérotés par table. La table gothique reste un brouillon inutilisé :
Hanté utilise désormais la table horrifique complète, comme Enquêteur.
Une table vide est non tirable et non sélectionnable.

Sur une base ayant déjà importé le lot 6C, cette mise à jour complète les
deux tables classique et féerique sans créer de nouvelle règle :
0 créée, 2 complétées, 2 inchangées ; 0 règle créée, 5 inchangées.
Aucune migration supplémentaire n'est nécessaire.

La commande lit les cinq exigences du fichier
`starting-equipment-background-deferred-2014.json`. Les trois autres
obligations (souris, héritage, tatouage/objet de clan) restent ouvertes.
Les cinq règles sont :

| Historique | Table | Mode | Nombre |
|---|---|---|---:|
| Employé du carnaval | Féerique | Tirage | 1 |
| Égaré féerique | Féerique | Tirage indépendant, répétition possible | 3 |
| Hanté | Horrifique | Choix ou tirage | 1 |
| Enquêteur VRGR | Horrifique | Objet personnel ou tirage | 1 |
| Marin | Classique | Objet personnel ou tirage | 1 |

La possibilité de choisir un objet personnel est une alternative au tirage,
jamais un second octroi. Elle peut rester utilisable même lorsqu'une table
est en brouillon. Une règle de choix/tirage ne peut pas produire un résultat
depuis un brouillon. Les règles importées restent rattachées à leurs
configurations par clé stable et FK.

## Alimentation des résultats

Préparer un fichier JSON dans le même format que le fichier de métadonnées
(`importKey`, `name`, `dieSides`, `sourceReference`, `entries`).
Copier les métadonnées de la table choisie sans les changer, puis fournir
les lignes de contenu que le MJ possède et est autorisé à intégrer.
Une ligne peut couvrir plusieurs résultats du dé.

Chaque résultat possède une clé stable distincte, des limites `from`/`to`
inclusives, un nom de 200 caractères maximum et éventuellement un champ
`description` de 10000 caractères maximum. Les plages doivent couvrir
exactement 1..dieSides sans chevauchement ni trou. Le format n'est pas une
liste de chaînes anonymes (car la sélection devra conserver la clé et
le résultat du dé).

Exemple original de format de résultat (une seule ligne, à titre
d'illustration syntaxique ; il faut compléter la couverture du dé avant
de lancer l'import) :

    {
      "key": "fil-ambre",
      "from": 1,
      "to": 2,
      "name": "Fil d’ambre",
      "description": "Un fil translucide et lisse."
    }

Après initialisation, une table peut être fournie seule dans un fichier
additionnel : le fichier par défaut ne sera pas modifié, et les autres
tables seront conservées.

    php bin/console app:seed-starting-trinkets --file=data/mes-babioles.json --dry-run
    php bin/console app:seed-starting-trinkets --file=data/mes-babioles.json

L'import autorise le remplissage d'un brouillon et une réimportation
strictement identique. Un fichier vide de résultats ne vide jamais une
table déjà alimentée. Une modification de contenu divergent est refusée,
le futur éditeur devra gérer cette action explicitement. Les portées
privées sont prévues dans le modèle, mais cette commande est limitée aux
définitions officielles globales : ne pas y intégrer de table homebrew
comme si elle était officielle. Utiliser uniquement des données dont le
MJ dispose ; un contenu homebrew du MJ pourra être traité par le futur éditeur.

Le service `StartingTrinketSelection` ne persiste rien. Il valide les clés
pour les choix, tire selon les largeurs de plage et exclut une entrée déjà
obtenue lorsque la règle interdit les doublons. Sans répétition, le tirage
est pondéré sur les résultats encore éligibles, équivalent à relancer
jusqu'à obtenir une nouvelle entrée, sans boucle de rejets illimitée.

Sources des métadonnées d100 : Basic Rules 2014, chap. équipement
(https://www.dndbeyond.com/sources/dnd/basic-rules-2014/equipment),
et les trois ouvrages identifiés par leurs noms dans le JSON.
