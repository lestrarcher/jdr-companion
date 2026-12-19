# Créatures contrôlées — lot 2 : règles d'invocation

Prérequis : lots 1A, 1B et 1C appliqués. La migration ajoute une colonne JSON nullable à `spell_definition`. Aucun sort ni profil du bestiaire n'est modifié ou créé automatiquement.

## Référentiel

Ouvrir un sort existant, puis l'onglet « Invocation ». Une règle contient :
- Le genre du groupe, le décideur (joueur ou MJ), la durée indicative et les politiques de fin.
- Une ou plusieurs options, chacune avec une quantité exacte, un FP maximal facultatif, un éventuel incrément de FP par niveau supplémentaire, les types, les sous-types requis et une liste facultative de slugs autorisés.
- Des paliers de quantité absolus : un multiplicateur reste applicable jusqu'au palier suivant, sans cumul.

Les règles sont modifiables selon les mêmes droits que le sort. Une configuration obsolète est rejetée. Le niveau et la concentration du sort ne sont pas modifiables tant qu'une règle est présente.

### Exemples de configuration (à saisir au besoin, pas d'import automatique)

Pour Convocation de démon majeur (2014), au niveau de base 4 :
- groupe Invocation ; durée 60 minutes ; choix Joueur ;
- une option, quantité 1, type Fiélon (`fiend`), sous-type `demon`, FP 5, incrément 1 ;
- fin de concentration : décision manuelle (le démon peut rester présent sans contrôle), fin à 0 PV.
- Aucun palier de quantité. Le Barlgura doit exister au bestiaire avec un profil complet, le type et le sous-type adéquats.

Pour Invocation d'animaux (2014), au niveau de base 3 :
- type Bête ; quatre options (1 FP 2, 2 FP 1, 4 FP 1/2, 8 FP 1/4) ;
- paliers de quantité : niveau 5 ×2, 7 ×3, 9 ×4 ; incrément de FP 0 ;
- régler le décideur selon la convention de table.
- Le serveur accepte les mélanges de profils respectant l'option choisie.

Les familiers personnalisés continuent à utiliser les outils de gestion du lot 1. Les profils et apparences narratives distinctes ne sont pas remplacés par des statistiques inventées.

## API

- GET/PUT `/api/reference/{scope}/spells/{id}/invocation-rule` : règle, droits et empreinte de révision. PUT attend `{ "expectedFingerprint": "...", "rule": { ... } }` ; `rule: null` retire la règle.
- POST `/api/public/characters/{accessToken}/spells/invocation-options` ou `/api/sessions/{sessionId}/characters/{characterId}/spells/invocation-options` : aperçu en lecture seule. Corps : `sourceKey`, `method`, `castingLevel`, éventuellement les paramètres de progression/métamagie. Le serveur vérifie la disponibilité réelle du lancement, filtre les profils admissibles du référentiel de campagne et fournit les options résolues.
- Pour valider une sélection sans lancer le sort, joindre `expectedFingerprint` et `selection: { optionKey, entries: [{ referenceId, quantity, rolledHitPoints? }] }`. Les totaux physiques des dés de vie sont fournis sans modificateur ; le serveur calcule les maxima. Aucun jet de dés automatique.

L'aperçu ne consomme aucune ressource, ne crée aucune créature et ne modifie pas la concentration. Le MJ peut prévisualiser ses choix, mais l'attribution différée, l'interface de lancement et la création atomique avec le sort restent à raccorder au lot suivant. Les politiques de fin sont enregistrées, pas encore exécutées automatiquement. Les blocs de statistiques dynamiques ne sont pas compris dans cette version.

## Validation différée

```bash
docker compose exec -T backend php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec -T backend php bin/phpunit tests/Service/SpellInvocationRuleTest.php tests/Integration/GenericSpellEffectCastingTest.php tests/Integration/ControlledCreatureTest.php
docker compose exec -T frontend npm test -- --watch=false --include='**/spell-invocation-rule.spec.ts' --include='**/spell-editor.spec.ts'
docker compose exec -T frontend npm run build
```
