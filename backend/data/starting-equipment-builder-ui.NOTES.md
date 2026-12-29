# Équipement de départ dans le créateur (lot 6)

La troisième étape du créateur Angular demande l'aperçu à l'API existante
`GET /campaigns/{campaignId}/characters/build/options` avec
`includeStartingEquipment: true` dans le JSON `selection`. L'option n'est
pas envoyée pendant les rafraîchissements ordinaires de formation.

L'API, réservée au MJ de la campagne, décrit les configurations visibles
et les candidats, à partir de la race, de la classe, de la sous-classe,
des formations et des capacités proposées. Les choix de capacités sont
évalués par le résolveur existant sans persister d'octrois. Le POST final
recalcule et valide tout ; le récapitulatif du navigateur n'est jamais
accepté comme une attribution. La prévisualisation est réservée au niveau 1.

- Si une seule configuration exploitable existe, elle est proposée ;
  plusieurs portées valides imposent une sélection explicite.
- Les groupes sont indépendants ; choix d'objets par ID, quantités calculées,
  répétitions autorisées uniquement par la configuration, sacs dépliables.
- Le récapitulatif est calculé localement à partir des définitions serveur,
  par ID catalogue, et signale les limites et choix incomplets.
- Les changements de configuration et d'option effacent les sélections
  incompatibles. Un retour à la formation puis une nouvelle entrée dans
  l'étape recharge l'aperçu et remet les choix d'équipement à zéro.
- Le mode manuel complet reste disponible, y compris si l'aperçu échoue.
  Un historique sans configuration peut être explicitement géré manuellement.
- Les babioles et exigences différées sont affichées et exigent une
  confirmation de gestion manuelle. Ni tirage ni choix de table à ce stade.
- Le reçu serveur est indiqué dans le résultat de la création.

Pas de migration, de seed, de modification des personnages existants,
de changement du level-up ou de l'éditeur de configurations. La richesse
alternative et l'interface d'octroi effectif des babioles restent à faire.
