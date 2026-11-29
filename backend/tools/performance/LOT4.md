# Lot 4 — projection légère du panneau MJ

Branche `audit/performance`, base `141bbbf`. Lot 3B suspendu ; ses rapports et
son absence d'implémentation restent inchangés. Aucun commit, push, migration,
trigger, déploiement ou cache persistant. Analyse ciblée des composants actuels,
en réutilisant BENCHMARK, LOT1A/1B/1C, LOT2 et LOT3A3.

## Constat et périmètre

`SessionCharacters` charge initialement les personnages de campagne et les états
de session, puis rafraîchit ces derniers toutes les **60 secondes**. L'ancienne
liste appelle `CharacterSessionStateSerializer::serialize(..., true)` pour tous
les états, y compris non participants : profil complet et répertoire de sorts.

| Usage réel | Source conservée |
| --- | --- |
| Identité, résumé des classes, joueur, personnages jamais inscrits | Liste de campagne existante, inchangée |
| Cartes, PV courants/temporaires/max effectif, inspiration | `state`, `character.hitPoints`, sans changer les calculs |
| Effets actifs et terminaison | `activeEffects`, identité/nom de leur source et endpoints existants |
| Participation, lien portail, autorisation de niveau | `participating`, `accessToken`, `levelUpAllowed`, `revision` |
| Progressions, seuils, phases et actions descriptives | `character.progressions`, valeurs de `state.progressions`, référentiel de campagne chargé à l'ouverture |
| Modale Caractéristiques, équipement/harmonisation, retrait, aube | Lecture existante `listCharacterItems` à l'ouverture ; ses `effectiveAbilities` et objets, sans besoin du profil complet |
| Attribution d'objet, grimoire/parchemin | Catalogue d'attribution et lectures de sorts propres à cette modale, inchangés |
| Demandes/décisions de repos | Entrées/événements du composant et API de repos indépendante, inchangés |
| Ressources, charges, emplacements, états et valeurs personnalisées | État intégral conservé ; définitions/maxima de ressources et emplacements également conservés par prudence |

Les cartes actuelles ne présentent pas un éditeur générique de ressources ou de
conditions. On ne leur en ajoute pas. La totalité de ces valeurs et des maxima
reste néanmoins disponible dans la projection. Aucun état non participant n'est
filtré ; les personnages sans état restent dans la liste de campagne.

Le panneau et ses enfants ne lisent pas `spells`, les attaques, maîtrises,
caractéristiques calculées du profil, CA, vitesses, capacités détaillées, dons,
actions préparables ou définition du tracker. Les sorts utilisés par la modale
d'attribution proviennent d'autres endpoints, pas de `sessionState.spells`.
L'import des participants dans l'initiative utilise encore la liste complète :
ce consommateur distinct n'est pas modifié dans ce lot.

## Réalisation et garanties

- Nouveau GET authentifié `/sessions/{sessionId}/characters/dashboard` (`/api`
  via Angular). Même contrôle `CampaignVoter::MANAGE`, même sélection et ordre
  des états que la liste existante. Aucune écriture ni synchronisation ajoutée.
- `CharacterProfileSerializer::serializeForDashboard` ne construit que `id`,
  `name`, `hitPoints`, `resources`, `progressions`. Les helpers de ressources et
  progressions sont communs avec le profil complet ; contexte de lecture du lot
  1A limité à cet appel, avec les valeurs explicites de la session.
- `CharacterSessionStateSerializer::serializeForDashboard` réutilise le traitement
  de l'état, des maxima d'emplacements, PV effectifs et effets. Le répertoire de
  sorts n'est jamais construit dans cette projection. Les reçus de lancement et
  bonus internes sont filtrés comme avant, sur une copie de l'état.
- Les méthodes publiques de sérialisation complète et les réponses de mutations
  gardent leurs champs et traitements. Aucun changement des transactions métier.
- Type Angular dédié, sans prétendre qu'un profil partiel est un `CharacterProfile`
  complet. `SessionCharacters` seul utilise `listDashboard`, au chargement et lors
  des rafraîchissements. Les réponses complètes de mutations restent compatibles.
- Intervalle de 60 s, garde de lecture en cours, rejet des révisions inférieures,
  adoption des valeurs dérivées à révision égale, états locaux des modales et
  gardes des requêtes inventaire/référentiel/catalogue sont conservés.

Pas de nouvelle invalidation ni promesse de fraîcheur supplémentaire : les actions
avec réponse d'état continuent à l'adopter immédiatement ; les chemins repos et
attribution qui ne provoquaient pas de rafraîchissement immédiat ne sont pas
modifiés. Le rafraîchissement manuel/périodique reste disponible.

## Mesure HTTP avant/après

Docker local, PostgreSQL en lecture seule. Les états 27, 34 et 35 appartiennent
tous à la **session 2** : une seule liste est donc mesurée, contenant **8 états,
dont 2 non participants**, avant comme après. Aucun personnage retiré pour gagner
du temps. Un échauffement + trois mesures par projection et mode, sans campagne
Lot 0 et sans tests/build en concurrence avec la mesure.

« Avant » = endpoint complet conservé ; « après » = nouvel endpoint dédié, mesurés
successivement sur le même jeu de données et le même arbre de travail. Pas de
checkout/reconstruction de l'ancienne version. L'extraction du helper de
progressions ne change pas son contenu. Les chiffres sont propres à la liste,
pas une multiplication des anciennes mesures de services isolés.

| Mesure | Liste complète | Projection MJ |
| --- | ---: | ---: |
| Personnages / non participants | 8 / 2 | 8 / 2 |
| SQL, instrumenté | 2 268 | 417 |
| Appels `CharacterFeatureResolver::resolve`, instrumenté | 91 | 26 |
| Constructions `PlayerSpellDirectory::forCharacter`, instrumenté | 8 | 0 |
| CPU PHP léger médiane / p95=max, ms | 8 366,6 / 8 643,7 | 1 840,8 / 1 891,7 |
| HTTP léger médiane / p95=max, ms | 11 446,3 / 11 749,5 | 2 747,2 / 2 752,2 |
| Mémoire pic léger, Mio | 20 | 14 |
| CPU instrumenté médiane / p95=max, ms | 9 018,0 / 9 287,6 | 1 898,4 / 1 917,7 |
| HTTP instrumenté médiane / p95=max, ms | 12 311,7 / 12 456,5 | 2 728,0 / 2 808,4 |
| Mémoire pic instrumenté, Mio | 24 | 16 |
| Réponse JSON, octets non compressés | 653 044 | 23 027 |

SQL, compteurs, mémoire et taille sont identiques dans les trois itérations de
chaque groupe. Médiane = valeur centrale ; p95 = rang `ceil(0,95*n)`, donc maximum
pour n=3. Le gain CPU médian local léger est d'environ **78 %** ; ce n'est pas une
prédiction du CPU Alwaysdata.

Mesure réseau réelle sur serveur PHP loopback temporaire : routage, firewall,
voter, contrôleur, Doctrine et encodage Symfony sont exécutés en `prod`, debug
désactivé. Session authentifiée préparée en mémoire, sans mot de passe ni écriture
en base. Le login lui-même n'est pas testé. CPU serveur couvre `Kernel::handle`,
sans boot/préparation de session ni terminaison ; temps HTTP couvre aussi ces
coûts et le transport. Pic mémoire PHP absolu, pas RSS du conteneur. SQL exclut
les lectures préparatoires du harnais mais inclut celles du traitement HTTP.

Instrumentation limitée au processus de test : middleware DBAL et compteurs
d'entrée injectés sur le code source chargé, sans modifier les services du dépôt.
Mode léger sans ces instruments. Aucun accès production. Le listener n'écoute
que dans le conteneur, n'accepte que les GET des deux listes, impose la base
Compose et `default_transaction_read_only=on`. Il est arrêté en fin d'exécution.

Résultats locaux ignorés : `backend/var/performance/lot4-http.json`. Comparaison
stricte de tous les champs conservés après normalisation des clés, dans les deux
modes et toutes les itérations : **équivalente et stable**. Instantanés HMAC,
aucun nom ni token brut enregistré. L'access token est exclu des instantanés par
le banc existant et vérifié séparément dans le test de contrôleur. Empreinte de
toutes les tables publiques avant/après : **inchangée**.

## Validation

- Backend : **7 tests, 611 assertions** au total dans deux exécutions ciblées de
  `CustomFeatureEffectsTest`, exclusivement sur tables/séquences temporaires.
  Comparaison profil complet/projection, absence de mutation pendant la lecture,
  modifications PV et ressources, progression activée/désactivée, participation,
  autorisation, suppression d'effet, repos long et conservation des progressions.
  Contrôles existants de contexte, visibilité des ressources, cast/repos et
  transmission du contexte de session également exécutés.
- Contrôleur MJ sur fixtures temporaires : état non participant retourné, token
  conservé, propriétaire autorisé et autre propriétaire refusé par le voter réel.
- HTTP local : propriétaire 200, anonyme 401, session inexistante 404. Le jeu
  réel ne contient qu'un utilisateur : le refus interpropriétaires est testé au
  niveau contrôleur/voter sur fixtures, pas via un deuxième compte HTTP réel.
- Angular : **11 tests réussis** ; cartes actives/inactives/jamais inscrites, requête légère initiale,
  garde concurrente, dérivés à révision égale, participation/autorisation,
  modales statistiques/progressions, PV, fin d'effet, événement de repos,
  inspiration et réponse de liste obsolète. Tests avec HTTP mocks, pas navigateur.
- Build Angular et `lint:container` réussis. Avertissement SCSS préexistant :
  `feature-definition-manager.scss`, 11,30 ko pour un budget de 10 ko.
- Une première exécution Angular a signalé une URL incorrecte dans le **nouveau
  test** d'effet ; l'attente a été corrigée, sans changement applicatif associé.

Commandes depuis la racine (choisir une nouvelle sortie pour refaire la mesure) :

```powershell
docker compose exec -T backend php tools/performance/dashboard.php --output=var/performance/lot4-http-rerun.json
docker compose exec -T backend php bin/phpunit tests/Integration/CustomFeatureEffectsTest.php --filter '/test(Dashboard|FeatureReadContext|FeatureResourceBatch|FreeDailyCast|PortalEndpoints)/'
docker compose exec -T frontend npm test -- --watch=false --include=src/app/features/control-dashboard/components/session-characters/*.spec.ts
docker compose exec -T frontend npm run build
docker compose exec -T backend php bin/console lint:container
git diff --check
```

## Fichiers et limites

Application backend : `CharacterSessionStateController.php`,
`CharacterSessionStateSerializer.php`, `CharacterProfileSerializer.php`.
Frontend : `character-session-state-api.service.ts`, `session-characters.ts`,
`session-character.models.ts`. Tests : `CustomFeatureEffectsTest.php`,
`session-characters-inspiration.spec.ts`, nouveau
`session-characters-dashboard.spec.ts`. Outil ajouté : `dashboard.php`, et ce rapport.

Les trois mesures ne caractérisent ni les grandes campagnes ni la concurrence
de production. Le chargement initial de la liste de campagne, les endpoints de
modales et les réponses complètes des mutations ne sont pas optimisés. Le panneau
reste sensible au coût des capacités nécessaires aux ressources/PV ; 417 SQL ne
signifie pas coût nul. Aucun chargement paresseux supplémentaire imposé à l'UI.

Un futur affichage de sorts, attaques ou maîtrises dans ces cartes devra faire
évoluer explicitement la projection ; le type dédié empêche leur usage implicite.
Avant déploiement, contrôle manuel recommandé : ouvrir une vraie session, naviguer
dans les modales, attribuer/retirer un objet, déclencher l'aube et un repos, puis
vérifier le prochain rafraîchissement. Aucun test navigateur réel revendiqué.
