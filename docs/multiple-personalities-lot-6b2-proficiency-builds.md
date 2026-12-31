# Lot 6B.2 — Maîtrises, substitutions et expertises par build

Date de livraison : 31 décembre 2026. **Implémentation réalisée, en attente de validation humaine. Migration non appliquée à la base habituelle.**

## Périmètre et état Git

Branche conservée : `feature/multiple-personalities`. Le commit validé `8a6322c` du lot 6B.1 est préservé, ainsi que le merge ultérieur du chantier de suppression des personnages. Aucun commit ni push du lot 6B.2.

Références : [lot 0](multiple-personalities-lot-0-audit.md), [lot 6A](multiple-personalities-lot-6a-class-level-audit.md), [lot 6B.1](multiple-personalities-lot-6b1-background-builds.md).

L'arbitrage utilisateur a levé le blocage initial : les substitutions et choix d'expertises sont traités conjointement avec les maîtrises. Aucune restriction temporaire des parcours multi-build n'est introduite.

## Implémentation

`CharacterProficiencyChoice`, `CharacterProficiencySubstitution` et `CharacterExpertiseChoice` conservent leur propriétaire Character et reçoivent une relation nullable vers CharacterBuild. `null` représente une acquisition commune. Les collections historiques du personnage restent le stockage des acquisitions ; les services filtrent la portée demandée.

`TrainingAcquisitionScope` centralise la classification :

- Classe, sous-classe, historique et don : build concerné.
- Race : personnage commun.
- Capacité : attributions réellement acquises, ou provenance du choix de capacité enregistré ; les progressions donnent une portée commune. Plusieurs sources de même portée sont compatibles. Une provenance absente, manuelle non classifiable ou à la fois commune et propre au build est refusée.
- Prévisualisation de création : pour une capacité proposée sans acquisition persistée, seules des règles disponibles démontrant une portée unique permettent de déterminer le propriétaire. Aucun nom de capacité n'intervient.

Les constructeurs conservent le défaut actif pour les sources directement propres au build. Leur argument interne `false` désigne explicitement une acquisition commune ; une capacité exige une portée déterminée par le service. Un build étranger est refusé.

`CharacterProficiencyResolver`, `CharacterTrainingResolver`, `CharacterTrainingService` et `CharacterTrainingPresenter` acceptent un build explicite. Sans argument, ils utilisent l'actif. Historique et dons sont lus depuis ce build. Classes et niveaux restent communs. Aucun calcul ne change temporairement l'actif.

`CharacterProficiencyChoiceService` remplace uniquement les sélections de la règle et du propriétaire concernés. Les lignes inchangées conservent leur ID. Le lecteur de maîtrises post-repos filtre également les choix du build actif, sans changer les réserves ou le cycle de repos.

## Substitutions et sources mixtes

Une substitution suit la règle de maîtrise remplacée, non les autres règles participant au doublon. Le resolver retire uniquement cette contribution et conserve les autres sources. Le remplacement de la cible d'une substitution existante conserve son ID.

Cas vérifiés :

- Historique A + race commune accordent X : la substitution d'historique X vers Y appartient à A ; la contribution raciale X reste disponible. B ne reçoit pas Y.
- Deux builds avec le même historique : substitutions distinctes ; modifier A ne modifie ni la ligne ni le résultat de B.
- Substitution raciale : acquisition commune, applicable dans chaque calcul uniquement lorsque le doublon est effectivement présent. Si B ne possède pas la seconde source, sa maîtrise raciale d'origine demeure.
- Une capacité attribuée simultanément par race/progression et classe/historique/don ne permet pas de choisir arbitrairement une portée : l'écriture et le précontrôle de migration refusent l'ambiguïté.

Aucune maîtrise commune n'est supprimée de la base par le calcul d'une personnalité.

## Expertises et attributions manuelles

Les choix d'expertises suivent la source de leur règle et sont remplacés dans leur seule portée. Une expertise, même commune, ne produit aucun effet lorsque le build demandé ne maîtrise pas sa cible.

Le service contrôle les maîtrises effectives du build lors des acquisitions. Il protège aussi les expertises précédemment valides des autres builds lorsqu'une modification touche une maîtrise commune. Une modification invalidante est refusée ; les transactions restent à la charge des appelants existants, comme avant ce lot. Les tests de rejet n'annoncent pas de restauration automatique des objets PHP après exception.

Les attributions manuelles restent dans `CharacterManualGrant`, sans nouveau propriétaire ni migration. Leurs identifiants, acteurs et justifications sont conservés ; l'expertise manuelle reste conditionnée à la maîtrise effective. Aucune politique de portée future n'est introduite.

## Migration Version20261230010000

Nouvelle migration uniquement ; aucune ancienne migration réécrite.

1. Précontrôle des références defaultBuild et de leur appartenance.
2. Construction transactionnelle d'une table temporaire de classification des acquisitions. Vérification des sources directes et, pour les capacités, des attributions, choix et droits legacy disponibles. Les sources mixtes ou introuvables provoquent une exception indiquant les acquisitions concernées. Le nombre de lignes classées doit couvrir toutes les acquisitions.
3. Ajout de `build_id` nullable aux trois tables ; UPDATE vers le défaut uniquement pour les acquisitions démontrées propres au build. Aucune copie ni recréation de ligne.
4. FK composite `(build_id, character_id)` vers `(id, character_id)` de CharacterBuild, avec suppression en cascade, pour empêcher les propriétaires incohérents.
5. Remplacement de l'ancienne unicité par deux index partiels, pour chaque table :
   - `(character_id, grant_rule_id, cible) WHERE build_id IS NULL` ;
   - `(build_id, grant_rule_id, cible) WHERE build_id IS NOT NULL`.
   La cible est `proficiency_definition_id`, ou `original_id` pour une substitution. L'unicité des acquisitions communes est ainsi réelle malgré la colonne nullable.

La migration est irréversible : fusionner des acquisitions indépendantes ferait perdre leur propriété. Les précontrôles ne devinent pas une portée à partir d'une définition de capacité seule. Une acquisition historique dont la provenance ne peut plus être démontrée exige une reprise ciblée validée.

La migration suppose les migrations de builds, de choix de capacités et d'aptitudes d'historiques déjà exécutées. Le risque d'ordre antérieur décrit au lot 6B.1 reste à contrôler avant tout déploiement ; cette migration ne contourne pas ce précontrôle.

## Contrôles SQL et conservation

Contrôles via Docker et `dbal:run-sql`, en lecture seule sur la base habituelle. Le relevé du 30 décembre comptait 81 choix de maîtrises, 1 substitution et 10 choix d'expertises. Après les changements externes intervenus entre les sessions, le relevé du 31 décembre compte **63 choix, 1 substitution et 6 choix d'expertises**. Le présent lot n'a exécuté aucune suppression ou modification applicative sur cette base.

La requête sur `information_schema.columns` confirme **0 colonne build_id** sur les trois tables de la base habituelle : la migration n'y a pas été appliquée.

Le test de conservation reproduit la provenance de la substitution locale observée : historique `urchin-phb`, règle `phb-2014-background-urchin-phb-tools-automatic`, `thieves-tools` vers `woodcarvers-tools`. Les IDs de production ne sont pas codés en dur. Le test compare toutes les colonnes avant/après, hors nouvelle propriété, et inclut aussi des acquisitions raciales communes.

Sur les tables PostgreSQL temporaires, les tests exécutent réellement la migration et vérifient :

- IDs, personnages, règles et sélections identiques avant/après ;
- références propres dirigées vers le défaut et références communes nulles ;
- même sélection autorisée dans deux builds ;
- doublons refusés dans chacune des deux portées, sur les trois tables ;
- build étranger refusé par les trois FK composites ;
- provenance mixte refusée avant ajout des colonnes, avec données préservées.

## Vérifications

Connexion contrôlée : `jdr_companion_test`. Les suites d'intégration utilisent des tables temporaires et transactions avec rollback. Aucun `schema:update`, aucune migration sur la base habituelle.

Résultats confirmés le 31 décembre 2026 :

| Suite | Tests | Assertions |
| --- | ---: | ---: |
| `TrainingBuildScopeTest` | 11 | 1 120 |
| `StartingEquipmentCreationTest` | 16 | 1 750 |
| `CharacterFeatureChoicesTest`, filtre ciblé level-up / multiclassage / post-repos | 7 | 132 |
| **Total** | **34** | **3 002** |

Filtre exécuté : `testExistingCharacterWithoutAnyGrantCanLevelUp|testFullLevelUp|testFirstLevelChoice|testPostRestIcons|testInfusionAcquisitionReplacementAndMulticlassProgression`.

`lint:container`, `doctrine:schema:validate --skip-sync` et `git diff --check` : OK. La synchronisation avec le schéma habituel n'est pas revendiquée, puisque la migration n'est pas appliquée. Les suites complètes du dépôt n'ont pas été lancées.

## Fichiers et limites restantes

- Entités : `CharacterProficiencyChoice`, `CharacterProficiencySubstitution`, `CharacterExpertiseChoice`.
- Services : `TrainingAcquisitionScope` (nouveau), `CharacterProficiencyChoiceService`, `CharacterProficiencyResolver`, `CharacterTrainingResolver`, `CharacterTrainingService`, `CharacterTrainingPresenter`, filtrage ciblé dans `CharacterPostRestChoices`.
- Migration : `Version20261230010000`.
- Tests : `TrainingBuildScopeTest` (nouveau).
- Documentation : le présent fichier.

Pour le lot 6B.3 : isoler les langues et contextualiser leurs règles, lectures, acquisitions et prévisualisations. La partie langues des projections de formations conserve actuellement son comportement antérieur basé sur la personnalité active ; l'argument build de ce lot concerne les maîtrises et expertises. Le modèle existant d'expertises ne propose pas de source directe progression/capacité ; ce lot n'invente pas de nouveaux types de règles. Les maîtrises issues de capacités de progression sont partagées et testées.

Les provenances manuelles ou mixtes qui empêchent une classification unique restent des arbitrages explicites. Aucun transfert de niveaux, modification de PV, magie, inventaire, Angular ou activation publique. Arrêt pour validation humaine ; aucun commit, push ni déploiement de ce lot.
