# Attribution à la création (lot 5)

Le POST existant `/campaigns/{campaignId}/characters/build` (autorisation
`CampaignVoter::MANAGE`) accepte maintenant un champ optionnel
`startingEquipment`. Sans ce champ, ou avec `null`, la création manuelle
existante ne change pas. Exemple de forme (les identifiants sont illustratifs) :

```json
{
  "startingEquipment": {
    "classConfigurationId": 10,
    "backgroundConfigurationId": 20,
    "classChoices": {
      "groups": {"weapon": ["mace"]},
      "entries": {}
    },
    "backgroundChoices": {},
    "deferredHandling": "reject"
  }
}
```

- Les choix suivent les clés et identifiants renvoyés par le résolveur du lot 4.
  Aucune monnaie, liste finale d'objets ou maîtrise n'est acceptée du client.
- `backgroundConfigurationId` est obligatoire dans le mode automatique.
  `null` signifie explicitement que l'historique est absent ou géré
  manuellement (notamment les historiques homebrew pas encore configurés).
  Les choix d'historique doivent alors être vides.
- `deferredHandling` vaut `reject` par défaut. Si des babioles/objets
  narratifs restent à résoudre, le créateur refuse l'attribution automatique.
  `manual` est une décision explicite du MJ pour les traiter séparément ;
  leurs données restent dans le reçu, sans tirage ni octroi implicite.
- Après validation des caractéristiques, du premier niveau, de la sous-classe,
  des dons, des choix de capacités et des formations du personnage, les
  maîtrises permanentes sont résolues par `CharacterProficiencyResolver`.
  Les groupes d'armes, catégories d'armures et outils du référentiel sont
  associés aux IDs du catalogue par clés vérifiées (pas par noms traduits).
- Réutilisation de `CharacterInventory` pour respecter les quantités,
  modes empilables/individuels et règles existantes. Aucun achat ni équipement
  automatique. La monnaie est ajoutée en po, pa et pc, sans remplacer le
  portefeuille.
- Le grimoire générique `phb2014-gear-spellbook` du magicien est remplacé
  à l'attribution par le grimoire fonctionnel du mécanisme existant de
  `WizardSpellbookWriter`. L'apprentissage ultérieur réutilise ce même
  grimoire, et les grimoires existants ne sont pas modifiés.
- Un reçu d'attribution unique par personnage conserve les identifiants de
  configuration, les possessions effectivement obtenues, la monnaie et les
  obligations en attente. Il est retourné dans `startingEquipment` pour le
  POST automatique. Le verrou du personnage et l'unicité en base empêchent
  une seconde attribution. Aucun endpoint de réattribution n'est exposé.
- L'ensemble utilise la transaction déjà ouverte par le créateur. Une erreur
  annule la création, les niveaux/formations, les objets, la bourse et le reçu.
  L'attribution est appelée uniquement par la création, pas par le level-up.

Migration additive : `Version20261228170000` crée uniquement le reçu.
Aucun remplissage des personnages anciens ni modification des références existantes. Le mécanisme de grimoire peut créer, comme auparavant, une définition fonctionnelle propre à la campagne si elle n’existe pas.
Le reçu conserve des instantanés, et non des références qui seraient cassées
par une future édition/suppression de configuration.

Prochain lot : projection des configurations et choix dans l'interface
Angular, notamment mise à jour des candidats après les choix de maîtrises.
Le mécanisme de tirage/choix des babioles et la richesse alternative ne sont
pas implémentés ici. La réception des six sorts initialement choisis dans
le grimoire suit le parcours existant d'acquisition des sorts.
