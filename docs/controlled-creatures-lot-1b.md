# Compagnons et invocations — Lot 1B : occurrences persistantes

À appliquer après le lot 1A. Aucun changement de l'interface ni du lancement de sorts dans ce patch.

## Modèle

- Un groupe appartient à un personnage (pas à une séance). Il peut contenir plusieurs créatures de même profil, ou des profils différents. Les caractéristiques, vitesses, armes et capacités sont copiées une fois par référence au sein du groupe. Les images restent celles de la référence vivante. Les PV, le nom, l'apparence et la personnalité sont indépendants pour chaque individu.
- `kind`: `companion`, `summon`, `controlled`. La présence (`present`, `absent`, `ended`) est indépendante du contrôle (`player`, `gm`, `independent`). Une créature qui perd le contrôle du joueur n'est pas détruite. Un compagnon absent peut revenir. À 0 PV il n'y a pas de disparition automatique : les règles spécifiques à l'origine de la créature ne sont pas encore branchées.
- Les dégâts absorbent d'abord les PV temporaires, puis les PV courants. Les soins ne dépassent jamais les PV maximum. L'action PV temporaires remplace la valeur (le joueur choisit s'il conserve ou remplace ses PV temporaires). Les PV du personnage ne sont pas modifiés.
- Les profils de base doivent être renseignés (CA, PV, caractéristiques, vitesses). Par défaut les PV de référence sont utilisés, ou le MJ fournit les totaux de dés physiques avant modificateur, un par individu. Pas de calcul de bonus d'invocation, pas de lancer de dés serveur.
- Les limites techniques initiales sont de 64 créatures par groupe, 32 groupes actifs et 256 créatures actives par personnage ; une créature absente reste active. Les groupes terminés restent en base et les références utilisées ne peuvent être supprimées. Les listes opérationnelles n'incluent que les groupes non terminés.
- Création manuelle par le MJ uniquement (`source.type = manual`). La durée est indicative, aucun décompte ni expiration automatique. Les champs de provenance sort/capacité et concentration sont préparés, mais volontairement non remplis à ce stade. Aucune consommation de ressource.
- L'API du joueur utilise le lien de séance et les permissions du personnage. Les mutations exigent une séance ouverte. Le MJ peut reprendre ou retirer le contrôle, modifier les PV ou terminer une occurrence ; le joueur ne peut modifier que ses propres créatures sous son contrôle, masquer/rappeler ses compagnons et terminer une créature contrôlée. Il ne peut terminer un groupe contenant un individu encore actif qui lui échappe. Les PV, détails et image des créatures non contrôlées sont masqués dans sa projection. Aucun ajout libre au groupe côté joueur.
- Création transactionnelle et idempotente via UUID `requestId`. La révision du groupe est attendue à chaque mutation (409 sur révision périmée). Les verrous sont cohérents avec ceux des actions du personnage.

## Contrat API

Préfixes : MJ connecté `/api/characters/{characterId}/controlled-creatures` ; joueur `/api/public/characters/{accessToken}/controlled-creatures`.

| Méthode et suffixe | MJ | Joueur | Corps / réponse |
|---|---|---|---|
| GET `/` (sans slash final) | oui | oui | `{groups: [...]}` |
| GET `/references` | oui | non | `{references: [...]}` (profils utilisables) |
| POST `/` (sans slash final) | oui | non | création ci-dessous, `{group, replayed}` (201 ou 200 si reprise) |
| POST `/{groupId}/creatures/{creatureId}/actions` | oui | selon droits | `{revision, action, ...}`, réponse `{group}` |
| POST `/{groupId}/end` | oui | selon droits | `{revision}`, réponse `{group}` |
| GET `/{groupId}/images/{referenceId}/thumbnail` | non | oui | image uniquement si le profil est visible |

Exemple de création (identifiants à adapter au bestiaire local) :

```json
{
  "requestId": "f51c95ca-275a-4cc7-98db-2918790c9fbb",
  "name": "Loups invoqués",
  "kind": "summon",
  "sourceLabel": "Attribution manuelle MJ",
  "durationMinutes": 60,
  "entries": [{"referenceId": 12, "quantity": 8}]
}
```

Chaque entrée accepte facultativement `name`, `appearance`, `personality`, `control` (par défaut `player`) et `rolledHitPoints` (tableau des totaux de dés, de taille `quantity`). Le profil ne vient jamais du client. `profiles` dans la réponse contient les fiches indexables par leur `id`, `creatures` les individus liés par `referenceId` (null si inaccessible). Les indicateurs d'action `canEdit`, `canSetPresence`, `canSetControl`, `canEnd` doivent guider le frontend. Utiliser uniquement la révision de la dernière réponse serveur ; ne pas relancer une action de dégâts sur 409.

Actions : `damage`, `heal`, `temporary-hp` (avec `amount`), `rename` (avec `name`), `set-presence` (avec `presence` : `present` ou `absent`), `set-control` (avec `control`), `end` (aucun argument supplémentaire).

## Recette différée (DEV)

```bash
docker compose exec -T backend php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec -T backend php bin/phpunit \
  tests/Service/ControlledCreatureCommandsTest.php \
  tests/Integration/ControlledCreatureTest.php \
  tests/Integration/BeastAdministrationTest.php \
  tests/Service/WildShapeRules2014Test.php \
  tests/Service/WildShapeSessionServiceTest.php
```

La migration ajoute deux tables et leurs contraintes, sans modifier les données du bestiaire ou les états de séance existants. La migration descendante est volontairement irréversible. L'archive de développement ne contient pas l'environnement PHP/PostgreSQL/Docker : les tests ajoutés doivent être exécutés en DEV. La recette manuelle du 1A et l'essai de bout en bout de l'interface peuvent attendre le lot 1C. Les profils Barlgura / familiers ne sont pas fournis par ce lot. Les règles propres aux sorts, à leur concentration, aux changements de forme du familier et aux bonus du druide du Berger restent à implémenter.
