# Lot 1C — calculs secondaires du profil

## Périmètre et constats après le lot 1B

Référence de code : `08bbcb4`, branche `audit/performance`.
Le lot 1A partage déjà les règles runtime entre les ressources, caractéristiques,
PV et maîtrises du profil ; `CharacterResourceResolver` réutilise déjà ses règles
dans ses deux parcours. Le repository des règles de ressources joint déjà leurs
définitions. Ces optimisations ne sont pas réimplémentées.

Constats encore pertinents :

- Sans contexte de profil compatible, `CharacterProficiencyResolver::resolveBase`
  peut résoudre de nouveau toutes les capacités pour chaque règle liée à une
  capacité. Un essai de mutualisation locale n'a réduit aucun appel resolve sur
  les trois profils : modification retirée, service conservé inchangé.
- `CharacterTrainingResolver` chargeait les définitions et règles de maîtrises
  dans ses références, puis laissait `CharacterProficiencyResolver` relire ses
  propres règles. Les deux entrées du catalogue ne sont pas utilisées dans la
  résolution des langues/expertises ; elles restent nécessaires aux éditeurs.
- Les règles de capacités joignaient leurs capacités, mais pas leurs définitions
  de ressources. `ReferenceVisibility::allows` visite aussi ces dépendances,
  avant même de filtrer l'applicabilité des règles : origine des lectures lazy
  de ressources qui ne sont pas forcément accordées au personnage.

PV et caractéristiques : la Constitution est encore calculée pour les PV et
l'affichage, mais la résolution des capacités est déjà partagée. Les autres
appelants n'ont pas tous le même contexte. Les maximums de ressources fondés sur
une caractéristique utilisent historiquement un calcul sans progression ; ne pas
leur substituer le résultat du profil. Aucun élargissement du contexte 1A ni
nouveau cache de calcul n'a été ajouté pour ces cas. Les recherches unitaires des
pools gérés restent indépendantes ; ne pas transformer chaque `find()` en requête
groupée sans tenir compte de l'identity map Doctrine.

## Fichiers et garanties

- `src/Service/CharacterTrainingReferences.php` : paramètre facultatif pour
  omettre les deux catalogues inutilisés, comportement complet par défaut.
- `src/Service/CharacterTrainingResolver.php` : demande ce chargement réduit
  uniquement lorsqu'aucun jeu de références explicite n'est fourni.
- `src/Repository/CharacterFeatureRuleRepository.php` : collecte des identifiants
  des ressources encore lazy, puis un `findBy(id IN (...))`. Aucun chargement
  supplémentaire lorsque les ressources sont déjà initialisées dans l'identity
  map. Les contrôles de visibilité restent aux mêmes endroits, les capacités
  sans ressource et l'ordre des règles sont conservés. Les objets déjà modifiés
  en mémoire ne sont pas rafraîchis depuis la base.
- `tests/Integration/CustomFeatureEffectsTest.php` : plusieurs règles de maîtrise
  pour la même capacité, équivalence avec les références complètes ; chargement
  des ressources, isolation propriétaire, seuils et mutation des maximums.
- Ce rapport.

Aucun cache applicatif ajouté : seule l'identity map Doctrine existante est
utilisée pour initialiser les objets. Les règles d'acquisition et
d'activation, substitutions, expertises et choix restent distinctes. Aucune
modification des formules, des effets d'objets, des ressources consommées, des
recharges ou des contrats JSON. Aucun frontend, migration, commit ou déploiement.

## Mesure et validation

Référence fraîche `lot1c-before-full.json` sur le code versionné, puis
`lot1c-final-full.json` : états 27/34/35, opération `full`, modes instrumenté et
léger, un échauffement et trois itérations. SQL, répétitions et appels resolve
proviennent du mode instrumenté ; CPU et mémoire du mode léger. Médiane de trois
valeurs, p95 au rang supérieur (égal au maximum). Les fichiers JSON ignorés par
Git contiennent les échantillons, temps DBAL/écoulé, tailles JSON et instantanés.

La référence HTTP du lot 1B a la même empreinte de données et la même clé que
la nouvelle référence : réutilisée pour le contrôle ciblé de l'état 35.
Les anciennes campagnes 0/1A n'ont pas la même empreinte globale ; leurs chiffres
cumulés sont historiques, pas une expérience CPU à environnement constant.

Tests ciblés des effets personnalisés hors migrations : 13 tests, 1127 assertions,
réussis. Ils couvrent aussi l'isolation du contexte 1A, les progressions, fraîcheur
après mutation, les attaques, les choix et la consommation/recharge de ressources.
Fixtures dans des tables temporaires. `lint:container` réussi. Cinq tests ciblés
des PV permanents passent (472 assertions), notamment effets de progression,
perte/retour d'équipement, maximum inconnu et caractéristiques acquises.

Essai écarté : une jointure des ressources à chaque lecture de règles réduisait
SQL de 78 requêtes mais augmentait le CPU léger de 2884,5/2751,2/2423,0 ms à
3238,9/3084,4/2754,9 ms. Les instantanés restaient identiques, mais la réhydratation
répétée était contraire à l'objectif CPU. Cet essai est conservé dans
`lot1c-after-full.json` et `lot1c-http.json` pour traçabilité, sans être le résultat
final. Le chargement groupé remplace cette jointure. Les deux tests directement
concernés ont été relancés et passent (175 assertions).

## Résultats définitifs

| État | SQL avant → après | Répétitions exactes | Resolve | CPU léger médian ms | Mémoire légère Mio |
| --- | --- | --- | --- | --- | --- |
| 27 | 742 → 665 | 345 → 344 | 33 → 33 | 2884,5 → 2848,7 | 28 → 28 |
| 34 | 529 → 452 | 267 → 266 | 31 → 31 | 2751,2 → 2707,4 | 26 → 26 |
| 35 | 722 → 645 | 329 → 328 | 27 → 27 | 2423,0 → 2388,8 | 26 → 26 |

Les comptes SQL sont identiques sur les trois itérations instrumentées : 77
requêtes évitées par état (10,4 %, 14,6 %, 10,7 %). La plupart sont des lectures
unitaires de définitions distinctes : la faible baisse des répétitions *exactes*
est donc normale. Le CPU baisse de 1,2 %, 1,6 %, 1,4 % sur cette série seulement ;
aucun gain CPU statistiquement significatif n'est établi avec trois échantillons.
La mémoire légère est inchangée ; la mémoire instrumentée de l'état 27 passe de
30 à 28 Mio, celle des autres états reste à 28 Mio.

| État | Temps écoulé léger avant → après ms | CPU après p95 = max ms | DBAL après médian ms |
| --- | --- | --- | --- |
| 27 | 3584,2 → 3518,9 | 2865,5 | 812,6 |
| 34 | 3380,3 → 3318,4 | 2723,0 | 731,5 |
| 35 | 3072,9 → 3080,3 | 2413,0 | 741,2 |

Les six groupes d'instantanés avant/après sont identiques et stables entre modes.
Ils sont aussi identiques à la référence du lot 1B, à empreinte et clé identiques.
Le résultat justifie le petit chargement groupé et la suppression de deux lectures
inutilisées, mais pas une extension du cache de calcul aux PV/caractéristiques.

Comparaison historique des comptes (lot 0 / 1A / 1B / 1C) :

| État | SQL | Répétitions exactes | Resolve | SQL évité cumulé depuis lot 0 |
| --- | --- | --- | --- | --- |
| 27 | 1243 / 1022 / 742 / 665 | 844 / 623 / 345 / 344 | 46 / 33 / 33 / 33 | 578 (46,5 %) |
| 34 | 680 / 563 / 529 / 452 | 418 / 301 / 267 / 266 | 44 / 31 / 31 / 31 | 228 (33,5 %) |
| 35 | 2897 / 2143 / 722 / 645 | 2501 / 1747 / 329 / 328 | 40 / 27 / 27 / 27 | 2252 (77,7 %) |

Les valeurs CPU historiques du lot 1B (3273,8 / 2807,0 / 2512,4 ms et recontrôle
de l'état 27 à 2957,1 ms) restent dans `LOT1B.md`. La référence fraîche ci-dessus
évite d'attribuer leurs variations d'environnement au lot 1C. Aucun pourcentage
de CPU cumulé n'est déduit de séries prises dans des conditions différentes.

HTTP local, état 35, trois réponses HTTP 200 et instantanés identiques au lot 1B :

| Endpoint logique | Médiane lot 1B → finale ms | p95/max final ms |
| --- | --- | --- |
| Profil complet | 3422,4 → 3000,8 | 3172,7 |
| Gestion des sorts | 2937,9 → 2811,4 | 2899,9 |
| Choix de caractéristique de sorts | 372,4 → 321,5 | 354,4 |

Ces temps HTTP utilisent une référence historique compatible pour les données,
pas une mesure immédiatement antérieure : ne pas attribuer tout l'écart au lot.
Le contrôle compare les vrais endpoints sans exposer leurs tokens. Aucun moteur
de sorts n'a été modifié.

Vérifications finales : empreinte de toutes les tables publiques identique à
celle du début ; données de référence inchangées. Les tests de contexte (3 tests,
260 assertions) et de PV (5 tests, 472 assertions) sont également relancés sur le
chargement groupé final. `git diff --check` réussi. Rapports conservés localement :
`lot1c-before-full.json`, `lot1c-final-full.json`, `lot1c-final-comparison.txt`,
`lot1c-final-http.json`, `lot1c-final-http-comparison.txt`. Les sorties de l'essai
écarté restent distinctes et ne servent pas de bilan final.

## Reproduction

```powershell
docker compose exec -T backend php bin/phpunit tests/Integration/CustomFeatureEffectsTest.php --filter '/test(?!.*Migration)/'
docker compose exec -T backend php bin/phpunit tests/Integration/PermanentHitPointEffectsTest.php --filter '/test(AbilityProgression|AcquiredAbility|FeatureAndEquipment|UnknownMaximum|ExplicitProgression)/'
docker compose exec -T backend php bin/console lint:container
docker compose exec -T backend php tools/performance/benchmark.php --states=27,34,35 --operations=full --modes=instrumented,light --iterations=3 --warmup=1 --output=var/performance/lot1c-final-full.json
docker compose exec -T backend php tools/performance/benchmark.php --compare=var/performance/lot1c-before-full.json --against=var/performance/lot1c-final-full.json
docker compose exec -T backend php tools/performance/http.php --states=35 --iterations=3 --warmup=1 --output=var/performance/lot1c-final-http.json
docker compose exec -T backend php tools/performance/benchmark.php --compare=var/performance/lot1b-after-http.json --against=var/performance/lot1c-final-http.json
git diff --check
```

Pour une nouvelle référence avant changement, exécuter la même commande `full`
sur le code précédent avec une autre sortie. Ne pas écraser les rapports existants.
Toutes les mesures sont locales, en lecture seule, sans benchmarks concurrents.

## Risques résiduels

Trois mesures et trois personnages ne couvrent pas toutes les combinaisons ni la
charge en production. La visibilité doit rester contrôlée après chargement des
dépendances. L'identity map conserve sa sémantique habituelle : une modification
SQL externe nécessite toujours un refresh/clear comme avant ; ce lot n'ajoute
aucune durée de cache. Les sorts et le lot 2 restent hors
du périmètre ; aucune optimisation de leurs règles n'est engagée.
