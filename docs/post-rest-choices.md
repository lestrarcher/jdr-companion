# Choix renouvelables après un repos long

## Socle backend

- `post_rest_choice_definition` contient des choix de statut à option unique,
  configurés par clé stable et rattachés à une capacité du référentiel.
- `proficiency_grant_rule.renewable_after_long_rest` réserve une règle de
  maîtrise avec choix au parcours de repos long. Les options et acquisitions
  utilisent toujours le catalogue de maîtrises et `character_proficiency_choice`.
- `character_post_rest_choice_state` appartient au personnage (et non à une
  session). Le jeton de confirmation est régénéré après un repos long approuvé.
  Aucun repos court ne l'ouvre. Les sélections précédentes restent effectives
  jusqu'à la confirmation atomique du nouveau lot.
- Les options ne sont disponibles que si la capacité source est applicable et
  visible pour le propriétaire de la campagne. Les maîtrises permanentes sont
  exclues des options, y compris les armes déjà couvertes par un groupe PHB.
  Les parcours de création, de formation et d'expertise permanente ne
  proposent pas les règles renouvelables.
- La confirmation vérifie toutes les sélections et l'éligibilité courante
  avant de muter, sous le verrou du personnage. Aucun effet sur les sorts
  préparés ou les décisions de montée de niveau.

## API joueur

`GET /public/characters/{accessToken}/post-rest-choices` renvoie
`pending`, `token`, `states` (choix actuels et options) et `proficiencies`
(règles, nombres de choix, anciennes sélections, options disponibles).
Le profil de session joueur expose `postRestChoicesPending` pour ouvrir une
interface globale. Aucune nouvelle lecture côté tableau de bord MJ.

`POST /public/characters/{accessToken}/post-rest-choices` confirme le lot :

```json
{
  "token": "(jeton du GET)",
  "states": [{"key":"example-state","optionKey":"example-option"}],
  "proficiencies": [{"ruleId":123,"proficiencyIds":[4,5]}]
}
```

Les identifiants sont illustratifs. Un second repos long invalide l'ancien
jeton. Renvoyer les choix actuels les conserve, y compris les lignes de
maîtrise inchangées.

## Catalogue officiel et interface joueur

Après la migration, simuler puis importer le manifeste :

```bash
php bin/console app:dnd:import-post-rest-choices
php bin/console app:dnd:import-post-rest-choices --apply
```

Le manifeste `data/reference/dnd-2014-post-rest-choices.json` installe :
- une saison parmi quatre, liée à `racial-eladrin-mpmm-fey-step-4` ;
- deux maîtrises renouvelables, liées à `racial-eladrin-mpmm-trance-6` :
  les 74 armes individuelles et outils du catalogue 2014, sans groupe d'armes.

Une configuration différente déjà enregistrée est signalée comme un
conflit. Aucun choix de personnage n'est créé durant l'import. Un repos
long approuvé est nécessaire pour ouvrir la première sélection.

Le portail affiche la fenêtre globale de choix dès que le profil serveur
signale un droit en attente, même si l'onglet actif n'est pas celui des
sorts. Il présélectionne uniquement les choix encore disponibles et valide
tout le lot en un seul appel. La saison confirmée figure dans l'en-tête
du personnage. La préparation des sorts reste indépendante.

## Icônes conditionnelles des états post-repos

Après la migration `Version20261215220000`, ouvrir dans le référentiel D&D
**Capacités → Pas féerique (Éladrin MPMM) → Icônes conditionnelles**.
Le groupe de saison présente ses quatre options : sélectionnez une icône
de la bibliothèque pour chacune. L'enregistrement de ces associations est
indépendant du formulaire principal, avec les mêmes permissions que les
autres icônes conditionnelles (administration pour l'officiel).

`post_rest_choice_icon` associe la clé du groupe et de l'option à une icône.
L'API d'icônes existante accepte en plus `choiceKey` pour identifier ces
associations ; les choix de progression sans `choiceKey` restent inchangés.
Une icône configurée apparaît dans la fenêtre post-repos, et après
confirmation remplace l'icône de la capacité et de sa ressource.
L'ancienne icône reste active pendant un nouveau choix non confirmé.
Sans association applicable ou en cas de conflit, la capacité revient à son
icône de base (ou à l'icône générique). La suppression d'une association
ne modifie ni la saison du personnage ni ses maîtrises. Une icône encore
référencée ne peut pas être supprimée de la bibliothèque.

Le catalogue reste installé par manifeste ; l'éditeur complet des groupes
et règles post-repos est distinct de cet éditeur d'icônes.


## Descriptions conditionnelles selon le niveau du personnage

Les options d'état peuvent comporter `description` (texte complémentaire, chaîne
vide pour ne rien afficher) et `minimumCharacterLevel` (niveau total, de 1 à 20).
Ces deux champs sont facultatifs ensemble : les définitions historiques restent
valides. La sélection est possible quel que soit le niveau ; c'est uniquement le
texte de l'effet qui est conditionné au seuil. L'icône reste indépendante.

Dans le référentiel, chaque carte de saison permet de développer et enregistrer
sa **Description complémentaire** séparément de son icône. Les permissions sont
les mêmes que pour les icônes. Le texte de la capacité reste la base commune ; le
complément de l'option confirmée est ajouté sur la fiche. Une ressource associée
à une seule capacité visible reçoit également ce complément (avec sa description
propre, ou celle de la capacité si elle n'en a pas). Les réserves partagées ne
reçoivent pas arbitrairement la description de l'un de leurs pouvoirs.

La fenêtre post-repos montre les textes de toutes les options à titre de
comparaison et précise lorsqu'un effet n'est pas encore débloqué. La description
n'automatise ni les jets de sauvegarde, ni les dégâts, ni les états ; elle n'ajoute
aucun bonus de jeu.

Le manifeste contient les résumés des effets saisonniers MPMM (niveau 3).
Sur une installation existante, relancer `app:dnd:import-post-rest-choices`
puis `--apply`. L'action `update` complète uniquement les présentations
absentes, sans modifier les clés, les choix confirmés, les icônes ni les textes
déjà personnalisés (une chaîne vide est aussi un choix explicite).
Aucune migration supplémentaire n'est nécessaire.
