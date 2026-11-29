# Lot 2 — répertoire de sorts

## Périmètre et redondances restantes

Référence : `8f16703`, branche `audit/performance`. Les lots 1B et 1C sont inclus
dans cette référence locale ; ils ne sont pas supposés déployés en production.
Aucun commit, push, merge, déploiement, migration ou changement frontend.

Après 1C, `PlayerSpellDirectory` appelle encore `spellStatistics` pour chaque
acquisition, octroi de sous-classe/capacité, entrée de grimoire des Ombres et sort
préparé. Cette méthode ne reçoit que le personnage et la caractéristique : elle
recalcule les effets et résout les capacités pour chaque appel identique.
Les détails sont déjà dédupliqués par sort, mais chaque sort distinct déclenche
un `SpellCatalogue::get`, puis une lecture séparée de ses classes.

La disponibilité est déjà construite une fois par répertoire et les métamagies
acquises sont déjà résolues hors de la boucle des méthodes : aucun nouveau cache
pour ces mécanismes. Les règles et méthodes par source restent indépendantes.

## Optimisations et critères de partage

- Un tableau local à `forCharacter` conserve les statistiques par valeur de
  `Ability`. Les appels utilisent toujours le même personnage et le même service
  pendant cette construction synchrone. Intelligence, Sagesse, Charisme, etc.
  restent séparés ; la caractéristique vient toujours de la politique/source
  exacte, jamais d'un choix global pour le personnage.
- Le calcul historique `spellStatistics(Character, Ability)` reste inchangé :
  aucun contexte de progression n'y est ajouté. Le contexte de profil du lot 1A
  n'est pas injecté, car il pourrait modifier ce comportement. La résolution des
  octrois de progression continue de recevoir les valeurs explicites de session.
- Les statistiques inconnues ne sont pas conservées : une caractéristique
  absente peut être initialisée par un ancien appelant plus tard dans la
  construction. Les prochains appels peuvent donc la relire comme auparavant.
- `SpellCatalogue::getVisibleMany` lit les sorts demandés et leurs classes en
  groupe. Il conserve exactement le filtre propriétaire/origine de `get` et
  utilise le même sérialiseur et ses vérifications de dépendances. Les sorts
  invisibles, absents ou aux dépendances incohérentes sont omis, comme les anciens
  `get` interceptés par le répertoire. Aucun verrou ni transaction modifié.
- Le répertoire conserve sa liste ordonnée de sources ; seule la récupération
  des détails devient groupée. Les méthodes, coûts, restrictions, équipement,
  harmonisation, rituels, disponibilité et métamagies restent calculés par entrée.

Durée de vie : un seul appel à `forCharacter`. Aucun état stocké dans les
services, aucun cache persistant ou entre personnages. Une nouvelle construction
relit les caractéristiques, effets, ressources et références. Les lectures
unitaires restantes des octrois et objets sont conservées ; ce lot ne prétend
pas éliminer tous les appels SQL et n'introduit pas de refonte du moteur de sorts.

## Fichiers

- `src/Service/PlayerSpellDirectory.php`.
- `src/Service/SpellCatalogue.php`.
- `tests/Integration/SpellMetamagicTest.php` : tests de multiclassage et de lecture
  groupée, changement de caractéristique, alternance de personnages, catalogue
  privé et dépendances invisibles.
- Ce rapport.

## Protocole

Référence fraîche `lot2-before.json`, puis `lot2-after.json` : états 27, 34, 35,
opérations `full` et `spells`, modes instrumenté et léger. Un échauffement puis
trois itérations par cas/mode, sans campagne concurrente. SQL/répétitions/resolve
proviennent du mode instrumenté ; CPU et mémoire du mode léger. Médiane de trois
mesures ; p95 par rang supérieur, donc égal au maximum. Les JSON ignorés par Git
contiennent les échantillons, p95/maxima, temps DBAL/écoulé et tailles des réponses.

La référence HTTP 1C possède la même clé et la même empreinte globale que la
nouvelle référence locale. Elle est réutilisable pour vérifier les réponses ;
ses temps historiques ne constituent pas une mesure CPU avant/après contrôlée.
Les empreintes historiques 0/1A sont différentes, comme documenté dans 1B.

## Résultats

Sérialisation complète, médianes avant → après :

| État | SQL | Répétitions exactes | Appels resolve | CPU léger ms | Mémoire légère Mio | Baisse CPU mesurée |
| --- | --- | --- | --- | --- | --- | --- |
| 27 | 665 → 400 | 344 → 137 | 33 → 10 | 2945,2 → 1062,3 | 28 → 28 | 63,9 % |
| 34 | 452 → 250 | 266 → 106 | 31 → 11 | 2740,1 → 1233,7 | 26 → 26 | 55,0 % |
| 35 | 645 → 452 | 328 → 175 | 27 → 10 | 2445,0 → 1083,3 | 26 → 26 | 55,7 % |

Répertoire de sorts isolé, médianes avant → après :

| État | SQL | Répétitions exactes | Appels resolve | CPU léger ms | Mémoire légère Mio | Baisse CPU mesurée |
| --- | --- | --- | --- | --- | --- | --- |
| 27 | 533 → 268 | 288 → 81 | 27 → 4 | 2618,8 → 561,9 | 26 → 26 | 78,5 % |
| 34 | 324 → 122 | 216 → 56 | 25 → 5 | 2250,5 → 670,7 | 24 → 24 | 70,2 % |
| 35 | 512 → 319 | 272 → 119 | 21 → 4 | 1847,0 → 598,1 | 24 → 24 | 67,6 % |

Les comptes SQL et resolve sont identiques sur les trois itérations. Les gains
CPU ci-dessus sont ceux de cette campagne locale, sans extrapolation à Alwaysdata.
Les pics mémoire instrumentés baissent de 28 à 26 Mio pour les profils 34/35 ;
les pics légers sont inchangés. Les tailles JSON sont inchangées : profils
119526 / 88332 / 88863 octets, répertoires 86638 / 61033 / 62596 octets.

| État | Temps écoulé profil ms | Temps écoulé répertoire ms | CPU profil après p95/max ms | CPU répertoire après p95/max ms |
| --- | --- | --- | --- | --- |
| 27 | 3674,5 → 1434,9 | 3212,5 → 780,4 | 1113,6 | 588,2 |
| 34 | 3341,3 → 1597,5 | 2718,6 → 857,8 | 1262,5 | 681,1 |
| 35 | 3091,8 → 1462,8 | 2342,1 → 841,9 | 1112,8 | 635,5 |

### Gains cumulés historiques

| État | SQL profil lot 0 → 1C → 2 | Répétitions profil lot 0 → 2 | Resolve profil lot 0 → 2 | SQL profil évité depuis lot 0 |
| --- | --- | --- | --- | --- |
| 27 | 1243 → 665 → 400 | 844 → 137 | 46 → 10 | 843 (67,8 %) |
| 34 | 680 → 452 → 250 | 418 → 106 | 44 → 11 | 430 (63,2 %) |
| 35 | 2897 → 645 → 452 | 2501 → 175 | 40 → 10 | 2445 (84,4 %) |

Répertoire lot 0 → lot 2 : SQL 857 → 268, 436 → 122, 1772 → 319 ; resolve
28 → 4, 26 → 5, 22 → 4. La référence formalisée du lot 0 donne pour l'état 35
2540,7 ms de CPU léger et 1772 SQL, différente de la mesure exploratoire de l'audit
(2133 ms, 1770 SQL, 24 resolve). Ces séries ne sont pas confondues. Les instantanés
du lot 0 correspondent encore exactement aux douze résultats, mais son empreinte
globale diffère : pas de pourcentage CPU cumulé attribué aux lots à partir de ces
campagnes historiques. Les gains propres au lot 2 utilisent la référence fraîche.

### HTTP et garanties fonctionnelles

État 35, trois endpoints HTTP 200, instantanés identiques à la référence 1C :

| Endpoint logique | Médiane 1C → lot 2 ms | p95/max lot 2 ms |
| --- | --- | --- |
| Profil complet | 3000,8 → 1630,6 | 1987,1 |
| Gestion des sorts | 2811,4 → 1486,8 | 1541,1 |
| Choix de caractéristique de sorts | 321,5 → 387,9 | 559,8 |

La dernière route n'est pas le chemin optimisé ; aucune amélioration ne lui est
attribuée. Les temps HTTP utilisent une référence historique compatible pour les
données, donc leur écart n'est pas une mesure CPU contrôlée. Le profil complet et
la gestion des sorts exercent la construction réelle du répertoire via Symfony.

Les douze instantanés de services sont identiques avant/après et stables entre
modes ; le comparateur HTTP retourne 0. La normalisation n'a pas changé et aucun
champ supplémentaire n'a été exclu. L'empreinte finale de toutes les tables
publiques est identique à celle relevée avant le travail : les données de référence
restent inchangées.

### Tests exécutés

- `SpellMetamagicTest`, hors migration : **16 tests, 1453 assertions**, réussis.
  Inclut les deux nouveaux tests : deux caractéristiques pour le même sort acquis
  par des classes différentes, plusieurs sorts de même caractéristique, méthodes
  classiques/pacte, modification de score, autre personnage puis retour au premier,
  ordre stable ; équivalence get/batch, sort privé, propriétaire distinct, mutation
  du catalogue, dépendance de classe invisible, identifiant absent et liste vide.
- `CustomFeatureEffectsTest`, sélection indiquée ci-dessous : **7 tests,
  598 assertions**, réussis. Progressions explicites, choix de caractéristique,
  races/dons, droits irréversibles, consommation de ressources et recharge après
  repos, endpoints de session.
- `lint:container` et `git diff --check` réussis.

Rapports locaux ignorés : `lot2-before.json`, `lot2-after.json`,
`lot2-comparison.txt`, `lot2-http.json`, `lot2-http-comparison.txt`.

## Reproduction

```powershell
docker compose exec -T backend php bin/phpunit tests/Integration/SpellMetamagicTest.php --filter '/test(?!Migration)/'
docker compose exec -T backend php bin/phpunit tests/Integration/CustomFeatureEffectsTest.php --filter '/test(ProgressionChoice|LegacyDefaults|DirectAbilityChoice|FreeDailyCast|PortalEndpoints|IrreversibleUnlock|OfficialRace)/'
docker compose exec -T backend php bin/console lint:container
docker compose exec -T backend php tools/performance/benchmark.php --states=27,34,35 --operations=full,spells --modes=instrumented,light --iterations=3 --warmup=1 --output=var/performance/lot2-after.json
docker compose exec -T backend php tools/performance/benchmark.php --compare=var/performance/lot2-before.json --against=var/performance/lot2-after.json
docker compose exec -T backend php tools/performance/http.php --states=35 --iterations=3 --warmup=1 --output=var/performance/lot2-http.json
docker compose exec -T backend php tools/performance/benchmark.php --compare=var/performance/lot1c-final-http.json --against=var/performance/lot2-http.json
git diff --check
```

La référence avant a été produite avec les mêmes options sur le commit de départ.
Choisir de nouvelles sorties lors d'une nouvelle campagne ; ne pas écraser les
rapports existants. Exécution exclusivement en Docker local, mesures en lecture
seule, tests sur tables temporaires. Aucun token ou donnée personnelle ajouté au dépôt.

## Risques résiduels

Trois échantillons par cas ne caractérisent pas les queues de latence ou la charge
multiutilisateur en production. Les trois états ne couvrent pas toutes les
combinaisons de règles. Si `spellStatistics` reçoit ultérieurement d'autres
paramètres (source, progression, bonus spécifique à un sort), la clé locale doit
les distinguer ou le partage doit être supprimé. Aucun bug métier préexistant
n'est corrigé dans ce lot et aucune résolution implicite de session n'est ajoutée.
