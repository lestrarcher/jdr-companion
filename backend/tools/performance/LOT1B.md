# Lot 1B — lectures des choix de capacités

## Périmètre et architecture

Branche `audit/performance`, référence de code `ae86f53`. Aucun changement frontend,
de migration ou de contrat API. Aucun commit ni déploiement réalisé.

Fichiers : `src/Service/FeatureChoiceReader.php`,
`tests/Integration/CharacterFeatureChoicesTest.php` et ce document.

Trois optimisations locales à un appel d'évaluation :

- Les options SQL d'un groupe sont lues une fois, même si plusieurs octrois du
  groupe sont applicables. L'ordre, l'hydratation, la visibilité et la validation
  des prérequis sont conservés pour chaque octroi.
- `selectedRules()` conserve le même point fixe de validation des sélections,
  puis évite la construction des motifs d'indisponibilité de tout le catalogue.
  `evaluate()` continue de produire l'intégralité du modèle public.
- Les faits SQL d'acquisition et les sources d'octroi d'un sort sont lus une fois
  par slug dans l'évaluation, y compris dans les alternatives `anyOf`.
  L'éligibilité n'est jamais mémorisée : l'intersection avec les capacités connues
  est recalculée à chaque passage du point fixe.

Les tableaux sont des variables locales, sans état sur le service, sans cache
entre appels ou requêtes. Le contexte du lot 1A continue de partager les règles
résolues ; sa durée de vie n'est pas étendue. Les évaluations d'acquisition,
d'activation, de progression et de simulation restent indépendantes. Une nouvelle
lecture après mutation relit options, acquisitions et octrois. Aucun regroupement
entre propriétaires ou personnages. Les lectures globales des octrois et les
gates restent inchangées : les partager plus largement demanderait un contrat
de contexte supplémentaire, hors de ce correctif.

## Méthode et limites de comparaison

La clé de normalisation du lot 0 est toujours disponible, mais l'empreinte des
données locales diffère de celle du lot 1A avant ce travail. Une référence avant
correctif a donc été mesurée avec le code versionné, sur les données actuelles.
Aucune donnée n'a été restaurée ou modifiée pour rendre les rapports compatibles.
Les chiffres historiques ne constituent pas une comparaison à données constantes.

Sérialisation complète : états 27, 34, 35, un échauffement puis trois itérations
par état et mode. SQL/répétitions/appels proviennent du mode instrumenté ; CPU et
mémoire du mode léger. Médiane de trois valeurs, p95 par rang supérieur (donc
maximum avec trois échantillons). Les JSON locaux conservent aussi temps écoulé,
temps DBAL, taille JSON, maxima et p95. Les instantanés utilisent la normalisation
existante, sans nouvelle exclusion. Trois mesures ne permettent pas d'estimer
solidement la variance ou la charge de production.

## Résultats et validations

Résultats médians sur les données actuelles (avant = code `ae86f53`) :

| État | SQL avant → après | Répétitions exactes | Appels resolve | CPU léger ms | Mémoire légère Mio |
| --- | --- | --- | --- | --- | --- |
| 27 | 1022 → 742 | 623 → 345 | 33 → 33 | 2999,7 → 3273,8 | 28 → 28 |
| 34 | 563 → 529 | 301 → 267 | 31 → 31 | 2827,9 → 2807,0 | 26 → 26 |
| 35 | 2143 → 722 | 1747 → 329 | 27 → 27 | 2716,9 → 2512,4 | 26 → 26 |

| État | SQL évité par lot 1B | Temps DBAL instrumenté ms | Temps écoulé léger ms | CPU après p95 = max ms |
| --- | --- | --- | --- | --- |
| 27 | 280 (27,4 %) | 1148,1 → 931,9 | 3944,3 → 4031,0 | 3421,9 |
| 34 | 34 (6,0 %) | 833,5 → 816,5 | 3469,6 → 3519,8 | 2858,8 |
| 35 | 1421 (66,3 %) | 1895,0 → 806,6 | 4380,2 → 3169,6 | 2559,3 |

L'amélioration SQL est déterministe sur les trois itérations ; le gain CPU n'est
pas uniforme. L'état 27 présente une hausse sur cette première série, l'état 34
une différence faible. Ne pas présenter ces résultats comme une baisse générale
de CPU. Le pic mémoire instrumenté de l'état 35 passe de 30 à 28 Mio ; les pics
mémoire légers sont inchangés. Les tailles JSON restent 119526, 88332 et 88863
octets respectivement.

Recontrôle de l'anomalie CPU uniquement sur l'état 27, mode léger, même
échauffement et trois itérations avant/après : CPU médian 2948,0 → 2957,1 ms,
p95/max 3001,5 → 3023,2 ms, temps écoulé médian 3842,7 → 3703,1 ms, mémoire
28 → 28 Mio. Instantanés identiques. La hausse CPU de la première série n'est
pas reproduite ; aucun gain CPU significatif n'est démontré pour cet état.
Les deux séries sont conservées, sans remplacer la première par la plus favorable.

Historique (lots 0 / 1A) et résultat 1B :

| État | SQL lot 0 → 1A → 1B | Répétitions lot 0 → 1A → 1B | Resolve lot 0 → 1A → 1B | CPU léger historique lot 0 / 1A ms |
| --- | --- | --- | --- | --- |
| 27 | 1243 → 1022 → 742 | 844 → 623 → 345 | 46 → 33 → 33 | 4340 / 3364 |
| 34 | 680 → 563 → 529 | 418 → 301 → 267 | 44 → 31 → 31 | 3960 / 2991 |
| 35 | 2897 → 2143 → 722 | 2501 → 1747 → 329 | 40 → 27 → 27 | 3965 / 2836 |

Écarts SQL cumulés par rapport au lot 0 : 501 (40,3 %), 151 (22,2 %), 2175
(75,1 %). Les comptes SQL de la nouvelle référence avant correctif sont identiques
au lot 1A. Les six instantanés après correctif sont strictement identiques à ceux
des lots 0 et 1A avec la même clé, mais l'empreinte globale des données diffère :
ces écarts historiques ne remplacent pas une campagne à données constantes.
Pas de pourcentage de gain CPU cumulé attribué aux lots sur ces séries distinctes.

Validation fonctionnelle des services : comparateur avant/après réussi, six
groupes stables entre itérations et entre modes. Empreinte de toutes les tables
publiques inchangée avant/après chaque campagne et entre les campagnes actuelles.

Tests : les 65 cas existants de `CharacterFeatureChoicesTest` passent. Le nouveau
test a d'abord échoué sur un paramètre booléen de sa fixture DBAL ; corrigé avec
un littéral SQL, il passe séparément (1 test, 19 assertions). Il couvre le point
fixe avec sort octroyé par un autre choix, `anyOf`, les motifs, l'équivalence des
règles sélectionnées, la désactivation/réactivation, un autre personnage et des
ensembles de capacités connues distincts. Les tests existants couvrent notamment
prérequis, multiclassage, paliers, ressources, sorts, historique et propriétaire.
Les trois tests ciblés du contexte 1A passent (260 assertions) : isolation des
progressions/personnages/propriétaires, contexte imbriqué, acquisition/activation,
fermeture sur exception et fraîcheur après mutation du profil. `lint:container`
réussi. Les fixtures utilisent des tables temporaires avec rollback.

HTTP réel local, état 35, un échauffement et trois itérations par endpoint :
les trois réponses sont HTTP 200 et les instantanés sont identiques avant/après.
Le comparateur HTTP retourne 0. Les temps incluent la pile Symfony et le transport
loopback ; ils ne mesurent pas directement le CPU ou la mémoire du serveur.

| Endpoint logique | Médiane avant → après ms | p95/max avant → après ms |
| --- | --- | --- |
| Profil complet | 4520,6 → 3422,4 | 4847,8 → 3851,1 |
| Gestion des sorts | 4097,1 → 2937,9 | 4215,0 → 3039,4 |
| Choix de caractéristique de sorts | 394,3 → 372,4 | 488,2 → 376,2 |

Contrôle final : empreinte de toutes les tables publiques identique à celle
relevée avant correctif ; les données de référence n'ont pas changé.
`git diff --check` réussi. Seuls les trois fichiers annoncés sont modifiés/créés.

Rapports locaux : `var/performance/lot1b-{before,after}-full.json`,
`lot1b-comparison.txt`, `lot1b-{before,after}-http.json`.
Compléments : `lot1b-http-comparison.txt`, `lot1b-recheck-{before,after}-27.json`
et `lot1b-recheck-comparison.txt`.

## Commandes de reproduction

Sur le code avant correctif, produire `lot1b-before-full.json` et
`lot1b-before-http.json` ; sur le code corrigé :

```powershell
docker compose exec -T backend php bin/phpunit tests/Integration/CharacterFeatureChoicesTest.php
docker compose exec -T backend php bin/phpunit tests/Integration/CustomFeatureEffectsTest.php --filter '/test(FeatureReadContext|ProfileReadRefreshes)/'
docker compose exec -T backend php bin/console lint:container
docker compose exec -T backend php tools/performance/benchmark.php --states=27,34,35 --operations=full --modes=instrumented,light --iterations=3 --warmup=1 --output=var/performance/lot1b-after-full.json
docker compose exec -T backend php tools/performance/benchmark.php --compare=var/performance/lot1b-before-full.json --against=var/performance/lot1b-after-full.json
docker compose exec -T backend php tools/performance/http.php --states=35 --iterations=3 --warmup=1 --output=var/performance/lot1b-after-http.json
docker compose exec -T backend php tools/performance/benchmark.php --compare=var/performance/lot1b-before-http.json --against=var/performance/lot1b-after-http.json
git diff --check
```

Le recontrôle CPU utilise la même commande de benchmark avec `--states=27`,
`--modes=light` et les sorties `lot1b-recheck-before-27.json` puis
`lot1b-recheck-after-27.json`. Comparaison avec les mêmes options
`--compare` / `--against`. Pour le nouveau test seul :
`docker compose exec -T backend php bin/phpunit tests/Integration/CharacterFeatureChoicesTest.php --filter testSpellFactsFollowGrowingKnownFeaturesAndAreFreshAfterMutation`.

Les rapports sont ignorés par Git ; choisir de nouveaux noms pour une nouvelle
exécution. Exécuter les campagnes séquentiellement, exclusivement en Docker local.
Ne pas réutiliser un rapport si son empreinte de données ou sa clé diffère.

## Risques résiduels

Les trois états ne couvrent pas toutes les combinaisons métier. La mutualisation
suppose une évaluation synchrone sans mutation interne ; ne pas transformer ces
tableaux locaux en cache de service. Des modifications concurrentes externes
pendant une évaluation ne sont pas un mécanisme de synchronisation : le prochain
appel relit les données. Les nombres de résolutions et d'autres lectures restent
hors de ce lot. Aucun gain CPU de production n'est déduit des seules mesures locales.
