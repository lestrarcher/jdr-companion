# Résolution d'équipement de départ (lot 4)

Services sans écriture (aucun flush, aucun tirage ni création de possession).

- `availableConfigurations($campaign, $source)` donne les configurations
  visibles, avec ID et portée. Aucune priorité implicite.
- `describe($campaign, $source, $configurationId, $masteries)` donne les
  entrées fixes, groupes, options, contenus de packs et candidats autorisés.
  Les entrées et alternatives indisponibles restent identifiables.
- `resolve(...)` valide les choix des deux sources et renvoie la liste
  agrégée par ID catalogue, les pièces de cuivre et les obligations différées.

Exemple de structure de sélection (pour une seule source) :

```json
{
  "groups": {
    "weapons": ["two-weapons"]
  },
  "entries": {
    "groups/weapons/two-weapons/martial": [42, 42]
  }
}
```

Les clés sont fournies par `describe` ; cet exemple illustre seulement le
format. Une sélection d'objets fixe utilise `fixed/<entryKey>`, une sélection
dans une alternative utilise `groups/<groupKey>/<optionKey>/<entryKey>`.
Une alternative fixe ou un pack ne demande pas de sélection d'objets. Les
objets sont désignés par leurs IDs de catalogue, ce qui inclut les définitions
privées sans clé d'import. Aucun ID externe, choix supplémentaire, quantité,
prix ni dé de richesse n'est accepté. Les quantités sont celles du catalogue,
limitées à 9 999 par objet après agrégation.

## Raccordement à la création (lot suivant)

Le contrôleur/service de création devra autoriser le personnage et sa
campagne, déterminer les sources effectivement choisies et recalculer la
résolution à la validation finale. Ne jamais utiliser un résultat de preview
fourni par le client pour attribuer les objets.

`StartingEquipmentMasteries` est une liste **interne au serveur** d'IDs
d'objets maîtrisés. Le créateur devra la produire à partir des maîtrises
effectives résolues après les choix de race, classe, historique et sous-classe,
en développant les groupes d'armes/armures et en associant outils, jeux et
instruments à leurs définitions. Ne jamais accepter cette liste du client.
Une liste vide interdit les options exigeant une maîtrise, mais ne rend pas
les autres choix indisponibles. Les quatre restrictions officielles connues
sont contrôlées par clés stables, pas par libellés ; le modèle générique de
conditions personnalisables reste hors périmètre.

La résolution ordinaire ne remplace pas l'étape des babioles. Tout octroi
différé reste en attente dans `deferredRequirements`, y compris si sa table
est prête. `hasUnresolvedRequirements` signale ces obligations, pas une
autorisation de création. Le service n'effectue aucun tirage implicite.
Les historiques sans configuration doivent être traités explicitement dans
le créateur, et non remplacés par des équipements arbitraires.

Restent hors périmètre : richesse alternative, attribution transactionnelle
unique à la création, intégration grimoire, conception du parcours de
babioles (tirages persistés et choix), UI, multiclassage et level-up. Les
armes restent empilables ; ni achat, ni déduction de monnaie, ni équipement
automatique n'est effectué.
