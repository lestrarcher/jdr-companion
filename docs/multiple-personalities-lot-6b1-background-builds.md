# Lot 6B.1 — Aptitudes et choix d'historiques par build

## Périmètre

`CharacterFeatureResolver::isRuleApplicable` lit désormais l'historique du build déjà validé par `applicableRules` ou `acquisitionRules`. Sans argument explicite, ces méthodes conservent le build actif. Aucun changement temporaire de celui-ci n'est nécessaire.

`FeatureChoiceReader::isBuildScoped` inclut les historiques dans les sources propres au build, avec classes, sous-classes et dons. Race et progression restent communes. Le contrôle d'une seule source demeure obligatoire.

Les lectures, écritures, droits legacy, remplacements et fingerprints existants de `CharacterFeatureChoices` réutilisent cette classification et les filtres `build_id`. Aucune duplication de mécanisme. `CharacterAbilityCalculator` transmet déjà le build au resolver ; la correction suffit pour ses effets d'historiques, y compris si un contexte de lecture du build actif est fourni pour le calcul d'un autre build.

Aucun transfert de niveaux, modification de formations, PV, dés de vie, magie, équipement ou Angular. Le rapport 6A validé est conservé.

## Données et migrations

Contrôle local en lecture seule via Docker et `dbal:run-sql` : **0 acquisition et 0 droit legacy issus d'un historique**, avec ou sans `build_id`. Il n'y a pas de donnée locale à reprendre. Aucune migration complémentaire créée ou exécutée, aucune migration historique modifiée.

La version précédente du writer rejetait une source historique dans `isBuildScoped`, plutôt que d'enregistrer un choix commun. Les attributions fixes créées par la migration d'aptitudes d'historiques ne sont pas des acquisitions `character_feature_choice` et n'ont pas besoin de migration de portée.

Ces observations locales ne certifient pas les données de production. Avant déploiement, vérifier les versions réellement enregistrées et exécuter le précontrôle adapté au schéma disponible. Quand les deux colonnes de portée et la source historique existent :

```sql
SELECT 'choices' AS kind, count(*) AS total,
       count(*) FILTER (WHERE c.build_id IS NULL) AS unscoped
FROM character_feature_choice c
JOIN feature_choice_grant g ON g.key = c.grant_key
JOIN character_feature_rule r ON r.id = g.rule_id
WHERE r.character_background_id IS NOT NULL
UNION ALL
SELECT 'legacy', count(*), count(*) FILTER (WHERE l.build_id IS NULL)
FROM feature_choice_legacy_rule l
JOIN character_feature_rule r ON r.id = l.rule_id
WHERE r.character_background_id IS NOT NULL;
```

Si `build_id` n'existe pas encore, compter les mêmes acquisitions et droits legacy sans cette colonne. Si la colonne `character_background_id` n'existe pas, les historiques ne sont pas encore une source structurée de ces règles.

### Risque d'ordre de migration

`Version20261223040000` précède chronologiquement `Version20261223130000`, mais la seconde peut déjà avoir été déployée depuis main avant l'intégration de la branche personnalités. La première vérifie les sources sans connaître les historiques : une acquisition ou un droit legacy d'historique existant ferait échouer son précontrôle de provenance. Une migration corrective exécutée seulement **après** elle ne débloquerait pas ce cas.

**Arrêter le déploiement si le précontrôle trouve des lignes non scopées ou une provenance incohérente.** Préparer alors une reprise ciblée distincte, validée sur une copie isolée et ordonnée avant le point bloquant. Ne pas modifier une migration exécutée, ignorer le précontrôle, marquer une migration exécutée manuellement ou attribuer ces lignes arbitrairement au build actif/par défaut. L'affectation nécessite une provenance démontrée ; plusieurs builds partageant un historique ne permettent pas d'inférer le propriétaire.

Pour d'éventuelles lignes déjà scopées, contrôler également appartenance build/personnage, cohérence des sources et des chaînes `replaces_key`, ainsi que les collisions de slots/droits. Le présent lot n'autorise aucune correction de données de production.

## Vérification

La connexion de test a été vérifiée via `--env=test dbal:run-sql` : `jdr_companion_test`, distincte de la base habituelle. Les suites ciblées utilisent leurs tables temporaires et transactions existantes.

Exécution finale du 30 décembre 2026 via Docker et `php bin/phpunit` : **109 tests, 7 677 assertions, aucun échec ni erreur**, en 4 min 14 s.

| Suite | Tests | Assertions |
| --- | ---: | ---: |
| `BackgroundFeatureTest` | 2 | 230 |
| `CharacterFeatureChoicesTest` | 79 | 4 318 |
| `PermanentAbilityAdjustmentsTest` | 7 | 887 |
| `StartingEquipmentCreationTest` | 16 | 1 750 |
| `ImportBackgroundFeaturesCommandTest` | 5 | 492 |

`lint:container` et `git diff --check` passent également. La totalité des tests du dépôt n'a pas été lancée.
