# Icônes des dons

## Ce lot

- Un don (officiel ou personnalisé) dispose d'une relation optionnelle vers `reference_icon`, indépendante des capacités qu'il accorde.
- Le sélecteur partagé est disponible dans l'éditeur de dons ; sauvegarder le formulaire applique la sélection ou le retrait. Une référence déjà utilisée conserve le verrouillage de ses mécaniques, mais son illustration peut être modifiée par son éditeur autorisé.
- L'API expose `iconId`, `iconUrl` et `iconName` dans les références, les options du level up et le profil. Le profil récupère les métadonnées des icônes de dons en un lot. Le référentiel et les listes de choix utilisent une jointure pour éviter N+1.
- Les dons sont illustrés dans l'éditeur, l'onglet capacités de la fiche joueur, les fiches MJ/personnage, les aperçus du don racial et du don sélectionné au level up. Les listes natives restent inchangées (une option HTML native ne supporte pas fiablement une image).
- Une icône non assignée utilise l'illustration générique existante. Les utilisations d'une icône incluent désormais les dons et respectent la confidentialité des créations personnelles ; la clé étrangère empêche la suppression d'une image utilisée.
- Les capacités et leurs icônes conditionnelles conservent leur mécanisme actuel.

## Mise en place

Exécuter la migration Doctrine `Version20261217210000` via la procédure de migration habituelle, puis utiliser le client PostgreSQL connecté à la base cible.

L'association de données est volontairement séparée de la migration de structure : les images déjà importées en production peuvent être absentes sur une base de développement. Le script ne modifie que les dons officiels qui n'ont pas encore d'icône ; il n'importe aucune image, n'utilise aucun identifiant fixe et est réexécutable.

```bash
# Simulation (ROLLBACK par défaut)
psql -v ON_ERROR_STOP=1 -f backend/tools/associate-feat-icons.sql

# Après avoir contrôlé les propositions :
psql -v ON_ERROR_STOP=1 -v apply=true -f backend/tools/associate-feat-icons.sql
```

Ajouter les paramètres de connexion habituels à psql. Vérifier particulièrement les statuts « Don absent » (dont les variantes d'Initié à la magie si elles ne sont pas présentes sur cette base) et « Icône absente ». Une association manuelle existante n'est jamais remplacée.

39 propositions directes sont issues du manifeste d'import précédent. Si un don a plusieurs images, une seule image représentative est choisie (p. ex. feu pour Adepte élémentaire, dégâts pour Tireur d'élite, entrave pour Sentinelle). Les autres restent disponibles dans le sélecteur. Cuir de dragon et Peur du dragon réutilisent l'icône de la capacité officielle homonyme uniquement si elle est déjà configurée.

## Vérification

Dans le conteneur backend, lancer les tests d'intégration `tests/Integration/ReferenceIconsTest.php`. Dans le conteneur frontend, lancer la compilation et les tests Angular, dont `feat-manager.spec.ts` et `character-features.spec.ts`.

Vérifier manuellement :
1. Choisir et enregistrer une icône sur un don officiel déjà utilisé ; les règles existantes restent valides.
2. Actualiser le référentiel et la fiche joueur : l'illustration apparaît.
3. Vérifier l'aperçu du don sélectionné au level up et à la création d'un personnage avec don racial.
4. Retirer l'icône : le visuel générique revient.
5. Contrôler que l'icône apparaît dans les utilisations de la bibliothèque et qu'une icône utilisée ne peut pas être supprimée.
6. Sur un compte MJ, vérifier les dons personnels et les références officielles en lecture seule.
