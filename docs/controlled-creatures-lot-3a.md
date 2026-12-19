# Créatures contrôlées — lot 3A : lancement atomique et choix joueur

Prérequis : lots 1A, 1B, 1C et 2 appliqués. La nouvelle migration ajoute deux politiques de cycle de vie aux groupes ; les groupes déjà attribués restent en mode manuel.

## Parcours joueur

1. Dans le référentiel, saisir une règle d'invocation sur un sort (voir lot 2). Il faut un profil complet au bestiaire, avec son type, son sous-type et son FP renseignés.
2. Choisir le sort depuis le Grimoire ou les sorts rapides, puis sa source et son niveau d'incantation effectif.
3. Choisir une option et la quantité exacte proposée. Plusieurs profils admissibles peuvent être mélangés. Les PV moyens sont utilisés par défaut ; saisir des résultats physiques des dés de vie sans le modificateur pour chaque individu d'un profil si souhaité.
4. Confirmer : le serveur revalide l'accès au sort, le niveau de lancement, les ressources, la version de configuration et les fiches du bestiaire sous verrou. Il enregistre la dépense et le groupe dans la même transaction, ainsi que l'éventuel effet et la concentration.
5. Le groupe apparaît dans l'onglet Créatures avec son origine, son niveau effectif de lancement, son identifiant de concentration et ses PV indépendants.

Le reçu v6 comprend la sélection et l'identifiant du groupe. Une relance à identifiant de commande identique retourne le reçu historique sans recréer de créatures ni débiter de ressources. Les reçus v1 à v5 restent lisibles. Un sort sans règle continue son parcours existant.

## Cycle de vie

Les politiques sont copiées au moment du lancement ; modifier le référentiel ne transforme pas rétroactivement les occurrences :
- `end` à la fin de concentration : terminer tous les individus du groupe correspondant à l'identifiant exact de concentration.
- `release` : les individus encore contrôlés par le joueur deviennent indépendants, restent présents, leurs mécaniques sont masquées au joueur et le MJ décide de leur sort.
- `manual` : le groupe reste présent avec son contrôle précédent et une indication de concentration terminée ; le MJ décide. Pas de jet de dés automatique.
- `end` à 0 PV : terminer seulement l'individu concerné. Le groupe se termine quand tous ses individus sont terminés ; sa concentration se termine également si elle est encore active et ne maintient aucun autre effet ou groupe.
- Les durées sont indicatives, pas des chronomètres en temps réel. Le MJ termine les créatures au moment voulu.

Pour un démon comme celui de Jakharis, la règle peut utiliser `release` afin de conserver sa présence après la perte de concentration sans que le joueur conserve le contrôle. Le nombre de rounds restants et les jets de contrôle restent à la table.

## Choix MJ

Le MJ peut prévisualiser les choix avec l'endpoint de lot 2 et exécuter un lancement sélectionné via POST `/api/sessions/{sessionId}/characters/{characterId}/spells/invocation-cast` (droits de gestion de la campagne, état participant et session live). Même commande, même coût réel et même transaction que le lancement joueur. Une règle de sélection MJ ne peut pas être contournée avec un lien public.

**Restent à implémenter :** interface MJ pour résoudre l'invocation depuis une demande du joueur et attribution différée, gestion de l'identité persistante / réinvocation des familiers (ne pas configurer leur lancement automatique avant ce lot), bonus du Berger, profils de créatures à statistiques dynamiques, règles de contrôle particulières et données de bestiaire. Aucun import de Barlgura ni préconfiguration de sorts n'est effectué ici.

## Validation différée

```bash
docker compose exec -T backend php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec -T backend php bin/phpunit tests/Service/SpellInvocationRuleTest.php tests/Service/ItemSpellCastReceiptTest.php tests/Integration/GenericSpellEffectCastingTest.php tests/Integration/ControlledCreatureTest.php tests/Integration/MageArmorCastingTest.php
docker compose exec -T frontend npm test -- --watch=false --include='**/spell-cast-dialog.spec.ts' --include='**/player-spell-api.service.spec.ts' --include='**/player-spell-casting.spec.ts' --include='**/controlled-creatures.spec.ts'
docker compose exec -T frontend npm run build
```
