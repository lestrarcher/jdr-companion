# Icônes des actions communes

Les actions de « À mon tour » restent définies dans Angular. Cette évolution
est uniquement visuelle : pas de migration, de requête API, ni de modification
des règles, ressources ou calculs d'attaque.

## Import des fichiers locaux

Ne distribuer que des visuels dont l'utilisation dans le projet est autorisée.
Les fichiers graphiques ne sont pas inclus dans le patch. Le script importe
une sélection précise de fichiers depuis la bibliothèque locale `bg3-icons-library`.

Depuis Git Bash, dans le dépôt :

```bash
MSYS_NO_PATHCONV=1 docker run --rm \
  -v "D:/Dev/jdr-companion:/app" \
  -v "D:/Dev/bg3-assets/bg3-icons-library:/library:ro" \
  -w /app python:3.13-slim \
  python frontend/tools/import-action-icons.py --library /library
```

Ajouter `--dry-run` pour valider la sélection sans copier.
Le script refuse les sources manquantes ou ambiguës avant de copier. Si un
nom existe avec plusieurs contenus, préciser la source de son choix avec
`--source DESTINATION=chemin/relatif/dans/la/bibliotheque`. Les fichiers
existants sont protégés contre l'écrasement sauf avec `--replace`.

Pour Se cacher et Esquiver, les choix sont respectivement
`Hide_Bonus_Action_Icon.webp` et `Action_Dodge.png`. Pour Chercher, le visuel d’investigation est un candidat générique.
« Utiliser un objet » conserve un pictogramme de secours sans illustration réaliste. « Se relever » utilise l'icône du don
Athlète si elle existe. Les autres actions sans image conservent leurs icônes
Bootstrap. En cas d'image inaccessible, le même fallback est affiché.

## Vérification

- Dans le portail joueur, ouvrir « À mon tour » et vérifier les sections
  Action, Action bonus, Déplacement et Réaction.
- Contrôler notamment Attaquer, Foncer, Se désengager, Esquiver, Aider,
  Se cacher, Chercher, Utiliser un objet et Sauter.
- Ouvrir Attaquer, puis vérifier Bousculer, Agripper et les attaques
  communes. Les armes ordinaires ne changent pas.
- Vérifier les modales, l'affichage mobile et les capacités/sorts déjà illustrés.
- Exécuter les tests frontend et le build de production.

## Édition dans le référentiel officiel

Après la migration `Version20261218150000`, ouvrir **Référentiel officiel →
Actions communes**. Un administrateur du référentiel peut sélectionner une
image de la bibliothèque partagée dans chaque emplacement (action, action
bonus, déplacement, réaction, en-tête ou manœuvre). Le bouton Retirer
rétablit l'icône statique ou le pictogramme de secours. La catégorie
**Actions** est disponible dans la bibliothèque pour les nouveaux imports.

Le portail public charge la configuration graphique une fois à l'ouverture,
sans ajouter de requête à chaque rafraîchissement du personnage.
Actualiser un autre onglet après une modification dans l'éditeur.

Ruse (Roublard) est remplacée uniquement dans « À mon tour » par Foncer,
Se désengager et Se cacher en action bonus. La capacité reste présente dans
la fiche de capacités, et les actions ordinaires restent disponibles.
Les variantes de Foncer et Se désengager en action bonus utilisent les
visuels bleutés s'ils existent dans la bibliothèque locale. L'icône
d'attaque d'opportunité est également facultative.
Le sac à dos réaliste n'est plus utilisé par défaut pour « Utiliser un
objet » : un pictogramme reste visible jusqu'au choix d'une image adaptée.

## Enregistrement des images dans la bibliothèque du référentiel

Les fichiers statiques importés précédemment peuvent être enregistrés dans le
stockage partagé et associés aux actions, sans nouvelle migration. Utiliser
uniquement les images déjà choisies et autorisées pour le projet.

Depuis Git Bash (dépôt de développement, backend démarré) :

```bash
MSYS_NO_PATHCONV=1 docker compose exec backend mkdir -p /tmp/jdr-action-icons
MSYS_NO_PATHCONV=1 docker compose cp frontend/public/assets/icons/actions/. backend:/tmp/jdr-action-icons
MSYS_NO_PATHCONV=1 docker compose exec backend php bin/console app:icons:import-actions /tmp/jdr-action-icons --associate
MSYS_NO_PATHCONV=1 docker compose exec backend php bin/console app:icons:import-actions /tmp/jdr-action-icons --associate --apply
```

La première exécution de la commande Symfony ne fait qu'afficher les propositions.
`--apply` enregistre les fichiers sous leur SHA-256 et crée les entrées manquantes
dans la catégorie Actions. `--associate` est facultatif : il sélectionne les
visuels par défaut déjà utilisés dans les emplacements sans association.
Les associations existantes, noms et catégories d'images existantes sont
conservés. Une image déjà classée dans Capacités et associée à une action
apparaît également dans le filtre Actions ; une image réutilisée mais non
associée reste accessible via sa catégorie d'origine ou Toutes les catégories.
Les variantes bonus absentes ne sont pas forcées, pour conserver leurs fallbacks.
L'ancien sac à dos, s'il est présent, est seulement enregistré dans la bibliothèque.
Pour Boire une potion et les autres pictogrammes sans image statique disponible,
choisir ou importer une image dans l'éditeur comme d'habitude.

En production, après déploiement, exécuter la même commande depuis le backend
(en utilisant le chemin du dossier d'images réellement déployé ou une copie,
par exemple `../frontend/public/assets/icons/actions` s'il est présent).
L'import doit être exécuté séparément sur chaque environnement : la base de
données et le stockage persistant `backend/var/media/icons` sont locaux à
l'environnement.

Test d'intégration :
```bash
docker compose exec backend php bin/phpunit tests/Integration/ReferenceIconsTest.php --filter testImportActionIconsIsRepeatable
```
