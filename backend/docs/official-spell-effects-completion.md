# Effets des sorts officiels 2014 — livraison finale

Branche de préparation : `feature/official-spell-effects-import`.
Audit du 13 décembre 2026. Import appliqué uniquement en développement.

## Périmètre et nombres

Les 487 sorts de l’export fourni ont une entrée dans
[`dnd-2014-spell-effects-audit.json`](../data/reference/dnd-2014-spell-effects-audit.json),
avec leur source, durée, classement, motif et ciblage retenu. Le périmètre est celui
du catalogue compatible avec les règles 2014 : PHB et suppléments, pas seulement PHB.

| Classement exclusif | Sorts | Signification |
| --- | ---: | --- |
| Automatisés, au moins partiellement | 26 | 24 définitions génériques avec modificateurs, plus Aide et Festin des héros |
| Informatifs | 136 | Rappel persistant, sans modificateur mécanique |
| Exclus | 127 | Effets instantanés ou d’un round, sans nouveau suivi persistant |
| Reportés | 198 | Motif indiqué pour chaque sort dans l’audit |
| Total audité | 487 | Chaque clé d’import apparaît une seule fois |

**162 sorts pris en charge** : 160 associés à une définition générique, plus les
2 moteurs PV spécifiques. En dev : **163 définitions actives**, dont les 3
définitions de capacités préexistantes, et **256 versions au total**.

Cette livraison ajoute **22 sorts**, crée **70 nouvelles versions** et complète
**24 métadonnées de ciblage** : les 22 nouveaux sorts, Armure de mage et Bénédiction,
dont les définitions fonctionnaient déjà mais dont `target_type` était vide.
Les ciblages des lots 1 et 2 sont conservés après contrôle.

Les 164 anciennes versions conservent leur payload et leur association. Seul
`enabled` passe à false sur les 70 versions remplacées pour les futurs lancements.
Les occurrences existantes gardent leur numéro de version et leurs propriétés.

## Nouveaux sorts

Amitié avec les animaux, Feuille morte, Lien avec une bête, Maléfice, Marque du
chasseur, Aura magique de Nystul, Lévitation, Lien de protection, Antidétection,
Fusion dans la pierre, Sens de la distorsion, Domination de bête, Quête,
Suggestion de groupe, Dissimulation, Marche sur le vent, Bouclier de platine de
Fizban, Scrutation, Communion, Contact avec un autre plan, Globe
d’invulnérabilité et Aura sacrée.

Les variantes sur objets d’Aura magique de Nystul, Antidétection, Lévitation et
Dissimulation restent manuelles. Les cibles choisies dans l’application sont
des personnages participant à la même session ; les conditions de type de
créature, portée, visibilité et consentement se vérifient à la table.

## Mécaniques retenues

| Sorts | Automatisation exacte |
| --- | --- |
| Armure de mage, Bouclier de la foi | Formule et bonus de CA préexistants conservés |
| Grande foulée | +3 m de vitesse de marche |
| Hâte | +2 CA et avantage aux sauvegardes de Dextérité |
| Lien de protection | +1 CA, +1 aux six sauvegardes, résistance aux 13 types de dégâts |
| Protection contre le poison | Résistance au poison |
| Forme gazeuse | Avantage aux sauvegardes FOR/DEX/CON, interdiction d’incanter |
| Forteresse d’intellect | Résistance psychique, avantage aux sauvegardes INT/SAG/CHA |
| Lenteur | −2 aux sauvegardes de Dextérité uniquement |
| Mort simulée | Résistance aux 12 types de dégâts autres que psychiques |
| Ombre d’égarement | Résistance **radiante**, pas nécrotique |
| Aura de vie, Aura de pureté | Résistance nécrotique / poison du lanceur uniquement |
| Bouclier de platine de Fizban | Résistances acide, froid, feu, foudre, poison |
| Costume d’Outremonde de Tasha | +2 CA ; immunités dépendant du choix laissées manuelles |
| Danse irrésistible d’Otto | Désavantage aux sauvegardes de Dextérité |
| Protection primordiale | Résistances acide, froid, feu, foudre, tonnerre avant sa réaction |
| Sacre de la glace | Immunité froid et résistance feu |
| Sacre des flammes | Immunité feu et résistance froid |
| Transformation de Tenser | Interdiction d’incanter ; les maîtrises ne sont pas converties en avantages |
| Mot de pouvoir douloureux | Désavantage aux six tests de caractéristique et aux cinq sauvegardes autres que Constitution |
| Esprit impénétrable | Immunité psychique |
| Invulnérabilité | Immunité aux 13 types de dégâts |
| Prémonition | Avantage aux six tests de caractéristique et six sauvegardes |
| Aide, Festin des héros | Moteurs PV spécifiques inchangés, aucune définition générique concurrente |

« Automatisé » signifie que le moteur existant reçoit ces contributions pour ses
projections ou restrictions. Cela ne transforme pas les saisies de dégâts en un
moteur de combat et ne résout pas automatiquement les attaques/sauvegardes.

Les jets à dés supplémentaires (Bénédiction, Fléau, Assistance, Résistance), les
immunités aux états, les déplacements de vol, les vitesses doublées/divisées,
la CA négative de Lenteur et le plancher de Peau d’écorce restent informatifs.
Une formule alternative de CA 16 serait incorrecte pour le plancher de Peau
d’écorce avec un bouclier ; aucune approximation n’a été ajoutée.

Les résistances aux seules armes ou attaques **non magiques** ne sont jamais
converties en résistances générales : Peau de pierre, Sacre de la pierre,
Forme gazeuse et Marche sur le vent conservent cette précision informative.
Protection contre une énergie, Bouclier de feu et Amélioration de caractéristique
restent informatifs, car leur effet dépend d’un choix non transmis par le lancement.

Pour Lien de protection, distance, PV du lanceur, relancement et répercussion des
dégâts restent manuels : retirer l’effet dès qu’une condition de fin est remplie.
Pour Protection primordiale, retirer les résistances dès la réaction d’immunité,
puis gérer cette immunité brève manuellement. Pour les auras, les alliés ne reçoivent
aucune contribution automatique : seuls les bénéfices inconditionnels du lanceur
sont configurés. Le bonus d’abri de Fizban reste manuel afin de ne pas cumuler
abusivement plusieurs abris.

## Ciblage, surincantation et sorts mineurs

Le manifeste consolidé
[`dnd-2014-effect-targets-reviewed.json`](../data/reference/dnd-2014-effect-targets-reviewed.json)
contient les 160 sorts génériques. Il remplace l’exécution séparée des deux anciens
SQL pour cette livraison ; les fichiers historiques ne sont pas modifiés.

- Les sorts personnels ciblent uniquement leur lanceur, y compris les rappels
  d’aura. Ils ne donnent pas implicitement leurs bonus à tous les alliés.
- Les progressions linéaires utilisent `base + (niveau lancé − niveau de base) × supplément`.
  Les deux premiers lots sont contrôlés, notamment Grande foulée, Héroïsme,
  Invisibilité, Forteresse d’intellect, Vol, Charme-personne/monstre, Frayeur,
  Cécité/Surdité, Bannissement, Fléau élémentaire et Immobilisation de monstre.
- Fléau et Bénédiction : 3 + 1 cible par niveau supplémentaire ; Sieste : 3 + 1.
- Lenteur : 6 ; Lien télépathique de Rary : 8 ; Marche sur l’eau et Respiration
  aquatique : 10 ; Feuille morte : 5 ; Suggestion de groupe : 12.
- Marche sur le vent : **11 au total, lanceur compris**. Le rappel demande
  explicitement de sélectionner le lanceur ; cette présence n’est pas imposée
  par le contrat générique. Ce nombre est confirmé dans les
  [Basic Rules 2014 — Wind Walk](https://www.dndbeyond.com/spells/2301-wind-walk).
- Les augmentations de dégâts/durée restent des rappels textuels. Le moteur ne
  calcule pas une nouvelle durée ou une expiration à partir de ces textes.
- Pour les effets hostiles, résoudre l’attaque, les sauvegardes et les immunités
  avant de conserver le rappel. Retirer les occurrences sur les cibles non affectées
  ou libérées. Le lot 2 contient désormais cette consigne explicite.
- Les transferts de Maléfice, Marque du chasseur et du halo de Fizban restent
  manuels, sans nouvelle consommation d’emplacement ; leur rappel l’indique.
- Amis, Assistance, Résistance, Gourdin magique et Flammes sont testés par le
  véritable exécuteur, avec des emplacements épuisés : méthode `cantrip`, niveau 0,
  coût 0, aucune réserve débitée, occurrence unique et rejeu idempotent.

## Reports documentés

La liste exhaustive des 198 reports se trouve dans l’audit JSON, sous
`status: "deferred"`. Elle comprend notamment :

- Transformations de profils et PV : Métamorphose, Métamorphose suprême/de groupe,
  Formes animales et Changement de forme.
- Ciblages non représentables : Forme éthérée (1 puis 3/6 cibles aux niveaux 7/8/9,
  lanceur compris), Lueur d’espoir et autres groupes sans plafond réglementaire.
  La progression particulière de Forme éthérée est confirmée par les
  [Basic Rules 2014 — Etherealness](https://www.dndbeyond.com/spells/2087-etherealness).
- Auras dynamiques à bénéficiaires choisis : Passage sans trace ; son +10 en
  Discrétion est supporté, mais pas la sélection et la sortie des bénéficiaires.
- Séquences/conditions : Malédiction (concentration différente selon l’emplacement),
  Contagion, Pétrification, Prévoyance, Glyphe de protection, Symbole, Sommeil.
- Entités ou possessions : invocations, animations, familiers, montures, Simulacre,
  Urne magique, Projection astrale, Cage des âmes.
- Équipement : Arme magique/élémentaire/sacrée, Pierre magique, Flèches enflammées,
  Carquois magique ; aucun bonus n’est appliqué globalement à toutes les armes.
- Zones/objets/scènes : murs, terrains, capteurs, lumières et illusions indépendantes.
  Les variantes durant une heure de Contrôle des flammes et Façonnage de l’eau/de
  la terre sont reportées, pas classées comme purement instantanées.
- Conséquences persistantes de sorts instantanés : Esprit faible, résurrections
  avec malus, Mot de pouvoir étourdissant, Hurlement psychique et autres cas
  explicitement signalés dans l’audit. Mot de pouvoir douloureux, déjà configuré,
  est préservé et enrichi ; son étiquette de durée instantanée ne supprime pas sa
  douleur persistante.

## Import reproductible

Fichiers consommés par `tools/import-official-spell-effects.php`, dans l’ordre :

1. Ciblage consolidé `dnd-2014-effect-targets-reviewed.json`.
2. Socle `dnd-2014-spell-effects-baseline.json` : Armure de mage, Bénédiction,
   Immobilisation de personne, Sanctuaire. Les définitions existantes sont conservées.
3. Lot 1 `dnd-2014-spell-effects.json`.
4. Lot 2 `dnd-2014-spell-effects-lot2.json`.
5. Lot 3 `dnd-2014-spell-effects-lot3.json`.
6. Enrichissements `dnd-2014-spell-effects-enrichment.json`.

Aucun export non suivi à la racine, archive source ou générateur local n’est
nécessaire en production. Les références de sorts officiels doivent déjà exister
avec leurs clés d’import. Le script ne les crée pas et ne migre aucun schéma.

La simulation travaille sur des copies temporaires, puis les annule. Les tables
réelles et leurs séquences ne sont pas écrites. Le mode application englobe tous
les fichiers dans une transaction. Une référence absente, un ciblage divergent,
une association ambiguë ou une définition enrichie différente de
`expectedDefinition` provoque un échec avec rollback. Aucune option ne force un
écrasement. Un second passage sur les mêmes données ne crée aucune version.

## Commandes de production — à exécuter ultérieurement

Après intégration et publication du code et des fichiers de cette livraison sur
`main`, depuis un checkout `main` propre et à jour :

```bash
bash ./deploy.sh
```

Le script existant exige `main`, déploie le backend/frontend, applique les
migrations et contrôle les références. Il n’importe pas ces effets.

Puis ouvrir une session sur le serveur et exécuter :

```bash
ssh jdr-compagnon@ssh-jdr-compagnon.alwaysdata.net
set -e
cd /home/jdr-compagnon/www/jdr-companion/backend
APP_ENV=prod php tools/audit-official-spell-effects.php > /tmp/spell-effects-before.json
APP_ENV=prod php tools/import-official-spell-effects.php --dry-run
APP_ENV=prod php tools/import-official-spell-effects.php --apply
APP_ENV=prod php tools/import-official-spell-effects.php --apply
APP_ENV=prod php tools/audit-official-spell-effects.php > /tmp/spell-effects-after.json
APP_ENV=prod php bin/console cache:clear
```

Le deuxième `--apply` doit afficher `targetingUpdated: []` et `applied: 0` pour
chaque fichier. Les empreintes `characters` des deux audits permettent de vérifier
les personnages, états de session et occurrences ; une activité joueur simultanée
peut naturellement les faire varier. Les nombres globaux de capacités et versions
peuvent différer de dev, mais les 160 sorts de cette livraison doivent être associés.

## Vérifications dev

Résultat final : **174 tests, 9 487 assertions, tous réussis**. Le lint du
conteneur Symfony et `git diff --check` passent.

Import appliqué : 22 créations, 70 versions supplémentaires, 24 ciblages complétés.
Deuxième application : zéro modification. Dry-runs et tests préalables : snapshot
réel complet identique. Après import : payloads des 164 anciennes versions identiques,
empreintes des 25 personnages, 23 états de session et 10 occurrences identiques.

Commandes de vérification :

```bash
docker compose exec -T backend php tools/import-official-spell-effects.php --dry-run
docker compose exec -T backend php tools/import-official-spell-effects.php --apply
docker compose exec -T backend php tools/import-official-spell-effects.php --apply
docker compose exec -T backend php bin/phpunit tests --filter 'GenericSpellEffectCastingTest|TemporaryEffectsTest|MageArmorCastingTest|OfficialSpellEffectsReleaseTest|TemporaryEffectDefinitionTest|RollModifierSchemaTest|ArmorClassEffectsTest'
docker compose exec -T backend php bin/console lint:container
git diff --check
```

Les fixtures des tests sont temporaires ou dans des schémas jetables. Le test
`testLegacyHpEffectsAndSelectiveRestPolicies` couvre les moteurs Aide/Festin,
le cumul, la projection PV, les repos et les retraits. Le test d’import exclut
explicitement leurs clés du catalogue générique.

Limite de vérification : l’ancien script `tools/test-spell-hit-point-effects.php`
échoue avant ses assertions, car `spell-cast-services-fixture.php` instancie
`CharacterFeatureResolver` avec un seul argument alors que son constructeur en
requiert au moins deux. Son schéma jetable a été nettoyé. Cette ancienne fixture
n’a pas été refactorée ; les tests PHPUnit actuels utilisent le vrai conteneur.
Pas de test navigateur ni de build frontend, aucun fichier frontend modifié.
Aucun commit, push ou déploiement de production effectué.
