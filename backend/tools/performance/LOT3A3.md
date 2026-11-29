# Lot 3A.3 — lectures secondaires du portail joueur

Référence : `90fbf73`, branche `audit/performance`. Aucun changement backend
applicatif, API, migration, polling ou déploiement. Aucun benchmark PHP/SQL.

## Constats et limites de la suppression

`CharacterFeatures` est déjà créé uniquement dans le cas `features` du switch :
il ne reste pas monté dans les autres onglets. En revanche, chaque nouveau tableau
de capacités déclenche une lecture de `/spells/ability-choices`.

Cette réponse dépend des acquisitions `character_feature_spell` actives, des
octrois activés et de leur politique CHOICE, du choix enregistré par personnage,
des noms des capacités/sorts et de la résolution de provenance avec les valeurs
de progression de la session. Le profil des capacités visibles ne contient pas
tous ces éléments. Une égalité des capacités, même profonde, ne prouve donc pas
l'égalité des choix. **La lecture à chaque profil reçu dans Capacités est
conservée**, conformément à la consigne de prudence. Pas de signature partielle
présentée comme une garantie métier. Ce volet de PERF-06 reste partiellement ouvert.

`PlayerSpells` reste volontairement monté après une consultation ou une ouverture
du dialogue rapide. `panelVisible` ne contrôlait que le rendu ; une révision
supérieure rechargeait la gestion même depuis État ou Vue d'ensemble.
Le composant pouvait aussi ignorer une nouvelle révision reçue pendant `busy`.

## Fichiers modifiés

- `frontend/src/app/features/player-portal/components/player-spells/player-spells.ts`
- `frontend/src/app/features/player-portal/components/character-features/character-features.ts`
- `frontend/src/app/features/player-portal/components/player-spells/player-spells.spec.ts`
- `frontend/src/app/features/player-portal/components/character-features/character-feature-spell-choices.spec.ts`
- `frontend/src/app/features/player-portal/player-spell-casting.spec.ts`
- Ce rapport.

## Déclencheurs et garanties

Gestion des sorts :

- Première lecture seulement lorsque le panneau est visible. Le dialogue rapide
  utilise toujours les sorts et disponibilités reçus dans le profil.
- Invalidation sur changement de token, révision supérieure, modification du
  contenu du répertoire ou sauvegarde historique. La comparaison JSON porte sur
  tout le répertoire, sans exclusion métier ; son ordre reste significatif.
- Une réponse de mutation déjà reçue, identique au répertoire adopté par le
  parent et au moins aussi récente, ne déclenche pas de lecture supplémentaire.
- Les invalidations pendant une lecture sont regroupées en une relecture après
  sa fin ; celles reçues panneau masqué attendent son retour.
- Une lecture au retour est conservée même sans différence observable : les
  options de gestion ne sont pas entièrement contenues dans le profil. Si une
  lecture est déjà en cours, le simple aller-retour n'en ajoute pas une seconde.
- Aucun démontage ajouté, ni effacement des filtres, sélections, détails ou
  commandes incertaines. Les mutations ne sont pas annulées lors du masquage.
- Une lecture déjà partie peut terminer après masquage. Pas de redirection vers
  la préparation depuis un panneau masqué. Les réponses d'un ancien token sont
  ignorées. Pas de boucle de retry automatique sur erreur.

Choix de caractéristiques : une seule lecture simultanée ; les changements reçus
pendant celle-ci provoquent une relecture groupée. Les lectures sont nettoyées à
la destruction. Une réponse partie avant une mutation ne peut pas écraser le choix
renvoyé par le PUT. Le PUT lui-même n'est pas annulé par ce mécanisme.

Les pollings profil 30 s/visibilité et décisions de repos 5 s sont inchangés.
La logique Wild Shape n'est pas modifiée. Pas de cache partagé ou persistant.

## Comparaison HTTP ciblée

Comptes des **lectures secondaires** uniquement : C = ability-choices,
S = gestion `/spells`. Les requêtes profil, décisions de repos, inventaire,
catalogues et mutations sont hors de ces comptes et restent indépendantes.
Avant : déduit du code de référence ; après : mocks ciblés et lecture du code.
Ce tableau n'est pas une capture réseau navigateur ni une mesure de production.

| Scénario isolé | Avant | Après |
| --- | --- | --- |
| Ouverture Vue d'ensemble, Sorts jamais monté | 0 C, 0 S | 0 C, 0 S |
| Poll sans changement, Sorts visible et déjà à jour | 0 S | 0 S |
| Poll sans changement, Capacités visible | 1 C | 1 C, conservé par prudence |
| Première entrée Capacités / première entrée Sorts | 1 C / 1 S | 1 C / 1 S |
| Passage Sorts vers État/Vue d'ensemble, sans modification | 0 S | 0 S |
| N profils de révisions croissantes, Sorts masqué, lectures terminées entre chaque | N S | 0 S |
| Retour Sorts après ces profils | 0 S si déjà actualisé en arrière-plan | 1 S |
| Retour Sorts sans modification observable | 0 S | 1 S de vérification conservatrice |
| Premier dialogue rapide depuis État | 1 S | 0 S |
| Répertoire modifié par MJ, même révision, Sorts visible | 0 S | 1 S pour actualiser la gestion |
| Même modification, Sorts masqué puis réouvert | 0 S | 0 puis 1 S |
| Acquisition : réponse de mutation adoptée par le parent, contenu/révision identiques | 0 S supplémentaire | 0 S supplémentaire |
| Cast : réponse adoptée, sans autre changement concurrent | 0 S supplémentaire | 0 S supplémentaire |
| Ressource/progression ou montée de niveau : nouvelle révision, Sorts masqué | 1 S | 0 S, puis 1 au retour |
| 3 invalidations de capacités avant la première réponse | 3 C concurrentes | 2 C séquentielles (initiale + rattrapage) |

Les modifications MJ ne changent pas nécessairement la révision de session :
le profil continue à être adopté normalement. Un changement du répertoire
déclenche désormais le rattrapage visible même à révision constante. Une modification
des seules options non représentées dans le profil reste vérifiée au retour dans
Sorts ; aucun signal API exhaustif n'est inventé dans ce lot.

## PATCH générique : proposition séparée, non appliquée

Dans `player-portal.ts`, la réponse de `updateByAccessToken` met à jour le profil
et `serverRevision`, mais pas `playerSpells`. La gestion ne corrige pas forcément
cela : `displayed` préfère le profil lorsque les révisions sont égales.
Proposition ciblée à valider : affecter `response.spells ?? []` après les gardes
`generation` et `isCurrent()`, avec tests de progression, consommation, PATCH
dépassé par une modification locale et concurrence. Aucun changement de ce chemin
dans ce lot ; une disponibilité peut rester ancienne jusqu'au prochain profil.

## Validation

Commandes Docker locales :

```powershell
docker compose exec -T frontend npm test -- --watch=false --include='**/player-spells.spec.ts' --include='**/character-feature-spell-choices.spec.ts' --include='**/player-portal-polling.spec.ts' --include='**/player-spell-casting.spec.ts'
docker compose exec -T frontend npm run build
git diff --check
```

Résultat final : **73 tests réussis dans 4 fichiers** (22 gestion, 5 choix,
3 polling, 43 lancement/intégration portail). Couverture ajoutée : montage masqué,
révisions différées, aller-retour rapide, sélections conservées, changements de
contenu à révision constante, réponses de mutation déjà adoptées, lectures anciennes,
acquisition pendant le masquage et regroupement des lectures de choix.

Les premiers passages ont révélé des attentes HTTP à adapter dans la suite de
lancement : nouvelle lecture à contenu modifié et lecture au retour dans Sorts,
suppression de la lecture au premier dialogue depuis État. Ces attentes ont été
rendues explicites ; les assertions métier et de commande incertaine sont conservées.
`git diff --check` réussit.
Build Angular production réussi. Seul avertissement :
`feature-definition-manager.scss`, 11,30 kB pour un seuil d'avertissement de
10 kB ; ce fichier n'est pas modifié par ce lot.

## Risques et contrôles manuels restants

- Pas de test navigateur réel ni de session MJ/joueur simultanée effectués.
- Vérifier en navigateur les onglets, filtres et dialogues après un changement MJ
  de capacité/sort, un palier de progression, une montée de niveau et un repos.
- Vérifier préparation, grimoire, objet équipé/harmonisé, parchemin et métamagies
  avec les personnages réels ; les tests de lancement ne remplacent pas cette
  couverture exhaustive des données.
- La comparaison JSON est linéaire dans la taille du répertoire et conservative
  face à un changement d'ordre. Aucun gain CPU navigateur chiffré n'est revendiqué.
- Les lectures de choix sur profils identiques restent volontairement présentes.
  Une suppression complète demanderait un contrat de fraîcheur couvrant leurs
  dépendances ; aucune modification backend ni lot 3B n'est engagé.
