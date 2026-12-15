# Secrets magiques supplémentaires — audit du 14 décembre 2026

Statut : mécanisme présent, parcours des personnages ayant déjà appris des sorts bloquant. Aucun changement de données ou de logique métier effectué.

## Fonctionnement existant

- `Dnd2014AdvancedSpellPolicies::lore()` configure deux choix au niveau 6, tours de magie compris, toutes les listes, quota `free` et classe de lancement barde.
- `Dnd2014SpellPolicyInstaller` installe une politique composée pour `college-of-lore`.
- Lecture seule en développement : cette politique existe bien (format 2), avec la règle `additional-secrets` et la politique de barde comme base.
- Les maxima de sorts suivent les niveaux de barde, pas les emplacements du multiclassage.

## Blocage à traiter dans un chantier ciblé de transition

`CharacterSpellAcquisitions::status()` privilégie les politiques des acquisitions existantes. Un barde ayant appris des sorts sous sa politique de classe avant le choix du collège reste donc attaché à cette politique sans les choix supplémentaires.

`CharacterSpellAcquisitions::context()` interdit explicitement de mélanger les politiques d'une même classe. Retirer simplement ce garde ne suffit pas : les lectures, quotas, remplacements et acquisitions historiques sont filtrés par identifiant de politique.

La révision MJ existante peut changer de politique, mais retire les anciennes acquisitions et crée un nouvel état réconcilié (`historicalValidation=false`). Elle n'est pas une transition automatique préservant la qualification historique des choix. Ne pas l'appeler silencieusement pendant une montée de niveau.

Suite recommandée : transition générique de la politique de base vers sa composition explicite, préservant identifiants, provenance, remplacements, qualifications et budgets déjà dépensés. Couvrir les chemins options, level-up, complétion historique, lancement et révision. Ne pas ajouter de politique parallèle spéciale barde ni migrer les personnages sans validation de ces invariants.

## Vérification

Inspection du moteur et lecture seule de la configuration. Le harness `php tools/test-official-spell-policy-cases.php` échoue avant ses scénarios : `test-character-spell-acquisitions.php:150` construit `CharacterFeatureResolver` sans son argument EntityManager obligatoire (même montage à la ligne 22). Les assertions Lore déjà présentes ne constituent donc pas une validation actuelle. Aucune fixture persistante n'a été créée : le harness utilise des tables temporaires et une transaction.

La tâche n'est pas déclarée terminée. Ce blocage est indépendant des icônes de capacités et des saisons de l'éladrin.
