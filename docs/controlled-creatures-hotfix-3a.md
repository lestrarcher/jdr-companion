# Lot 3A — Correctif du premier test utilisateur

- Le champ de version optimiste `ControlledCreatureGroup.revision` déclare explicitement le type Doctrine `integer`, comme `CharacterSessionState.revision`. Sans cela, le chargement des métadonnées pouvait déclencher `unsupportedOptimisticLockingType(null)`. La colonne SQL existante a déjà le bon type ; aucune migration supplémentaire.
- Le portail joueur n'affiche Créatures que s'il existe au moins un groupe non terminé. Inclut les compagnons momentanément absents et les créatures échappées au contrôle (le joueur peut constater leur présence sans avoir accès à leurs mécaniques).
- La réponse de session complète contient `hasControlledCreatures`, calculé par une requête indexée `SELECT 1 ... LIMIT 1`. Les projections MJ légères restent inchangées. Aucun nouveau polling ni chargement de fiches hors onglet.
- Après un lancement réussi, le booléen vient de la réponse du lancement ; après une attribution MJ, du rafraîchissement existant ; après la fin du dernier groupe, le panneau informe le portail et revient sur État. Le MJ conserve sa gestion pour les personnages sans groupe, afin de les attribuer.
- Si le dialogue indique encore un résultat incertain, réessayer la même commande après le correctif (ne pas créer une nouvelle commande).
