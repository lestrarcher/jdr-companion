# Lot 2C.2.2A — Bibliothèque d’icônes mutualisée

## Périmètre livré

Bibliothèque globale indépendante des campagnes et des sources d’images, import unitaire, recherche par nom, catégories, pagination (60 images), prévisualisation et sélection réutilisable dans les éditeurs de sorts officiels/personnels et de définitions d’effets temporaires. Aucun import BG3 et aucun changement d’affichage dans les interfaces joueur/MJ du lot B.

Catégories : `spell` (sorts), `feature` (capacités), `condition` (états), `item` (objets), `other` (divers). Une catégorie classe une image ; elle ne limite pas sa réutilisation. Les associations aux capacités, états et objets restent différées.

## Stockage et intégrité

- `MediaStorageService` écrit dans `backend/var/media/icons/<sha256>.<extension>`. Le volume Compose `media_storage` est déjà monté sur `/app/var/media` : aucun nouveau volume ou service de stockage.
- Le déploiement Alwaysdata existant met à jour le backend en place, puis vide son cache. Il ne supprime pas `var/media`. Le répertoire doit rester inscriptible par PHP et être sauvegardé avec la base ; ne pas assimiler tout `var/` à un cache jetable. Aucun accès ni déploiement en production effectué pour ce lot.
- Les anciens stockages des campagnes et du bestiaire restent dans leurs emplacements existants, sans déplacement périphérique.
- PNG, JPEG et WebP uniquement ; 2 Mio et 1 024 pixels par dimension maximum. Contrôles de validité de l’upload, MIME détecté, dimensions et décodage GD. Le nom fourni par le navigateur ne détermine ni le chemin ni l’extension.
- Déduplication exacte des octets par SHA-256, contraintes uniques sur empreinte/nom de fichier, insertion `ON CONFLICT`. Le second import retourne la référence existante avec `duplicate: true`, sans renommer ni reclasser l’image initiale. Deux encodages différents d’une même illustration restent deux fichiers différents.
- Écriture via fichier temporaire puis renommage. Images servies par Symfony avec `nosniff`, réponse privée et nom strictement validé.
- `spell_definition.icon_id` et `temporary_effect_definition.icon_id` sont des FK nullable avec `ON DELETE RESTRICT`. Une référence inconnue ou mal typée est rejetée avant écriture ; `null` retire l’association.
- La suppression d’une entrée de bibliothèque est réservée à l’administrateur et retourne 409 si elle est référencée. Les octets restent sur disque après suppression de l’entrée pour éviter une course avec un réimport concurrent. Le nettoyage physique des fichiers orphelins n’est pas implémenté.

Au contrôle initial, `reference_icon` contenait **0 ligne** : aucun média référencé à déplacer depuis l’ancien emplacement `public/uploads/icons` en développement. Pour un autre environnement ayant utilisé le premier patch, copier les fichiers référencés vers `var/media/icons` et vérifier leurs empreintes avant de basculer le code ; ne pas supprimer les originaux avant vérification.

## Permissions et API

Les comptes authentifiés `ROLE_USER` correspondent aux MJ, comme pour le référentiel personnalisé. Ils peuvent consulter/importer dans la bibliothèque commune. Les images importées sont donc partagées entre MJ. Les portails publics ne reçoivent pas de nouvel accès à ces routes dans ce lot.

| Route | Usage / droit |
| --- | --- |
| `GET /reference/icons?q=&category=&page=1` | Lecture authentifiée ; `items`, `page`, `hasMore`, `canUpload` |
| `POST /reference/icons` | Import authentifié multipart : `file`, `name`, `category` ; 201 ou 200 si doublon |
| `GET /reference/icons/image/{filename}` | Image authentifiée |
| `DELETE /reference/icons/{id}` | `ROLE_REFERENCE_ADMIN` ; 409 si référencée |
| Routes existantes de création/PATCH des sorts | Nouveau champ facultatif `iconId`, mêmes permissions officiel/propriétaire |
| `PATCH /reference/{scope}/temporary-effects/editor/{key}/icon` | `iconId`, `expectedIconId`, `expectedVersion` ; administrateur officiel ou propriétaire personnalisé |

Angular utilise le préfixe `/api`. Un administrateur ne peut pas modifier le contenu personnalisé d’un autre MJ via le scope personnalisé. La modification d’icône d’un sort acquis est autorisée ; les restrictions sur ses mécaniques et listes de classes demeurent.

## Versionnement et héritage visuel

L’identité d’un effet est sa ligne `effect_key` / `version = 1`, déjà utilisée pour sérialiser les modifications concurrentes. Son `icon_id` est une **métadonnée visuelle commune à toutes les versions**. Les lignes ultérieures n’en recopient pas la valeur. Le payload mécanique et son DTO demeurent inchangés.

Une modification visuelle verrouille cette identité, contrôle la dernière version ainsi que l’ancienne icône attendue, puis met à jour uniquement `icon_id`. Elle ne crée aucune version, ne touche ni `payload` ni `enabled` ni les occurrences actives. Les conflits concurrents retournent 409.

`ReferenceIconLibrary::effects()` fournit, par clé et version :

1. l’icône propre commune à l’effet, si présente ;
2. sinon l’icône actuelle du sort référencé par **cette version** ;
3. sinon `/assets/icons/reference-generic.svg`.

Cette stratégie permet aux anciennes occurrences de conserver leur source historique après dissociation/réassociation tout en bénéficiant d’une identité visuelle actualisable. Le lot B pourra utiliser cette projection sans relire les mécaniques depuis la dernière version. Les modifications visuelles ne sont pas figées dans les occurrences et n’ont pas d’historique indépendant.

Dans l’éditeur d’effets, la sélection est enregistrée immédiatement ; le libellé distingue surcharge, héritage du sort et icône générique. Il faut enregistrer ou annuler un brouillon mécanique avant de changer son icône. Dans l’éditeur de sorts, la sélection fait partie du brouillon et est persistée avec « Enregistrer ». L’import seul ajoute une image à la bibliothèque sans l’associer automatiquement.

## Fichiers

Backend :

- `src/Entity/ReferenceIcon.php` et `src/Controller/ReferenceIconController.php` : consolidation du patch existant.
- `src/Service/MediaStorageService.php` : stockage persistant et validation.
- `src/Service/ReferenceIconLibrary.php` : validation, lecture groupée et résolution visuelle.
- `src/Entity/SpellDefinition.php`, `src/Service/SpellCatalogue.php` : association facultative, projections DBAL et exception visuelle au verrou mécanique.
- `src/Entity/TemporaryEffectDefinition.php`, `src/Controller/TemporaryEffectLibraryController.php` : référence commune, projection et endpoint visuel protégé.
- `migrations/Version20261213133000.php` : migration initiale existante conservée.
- `migrations/Version20261213150000.php` : migration complémentaire.
- `tests/Integration/ReferenceIconsTest.php`, `tests/Integration/GenericSpellEffectCastingTest.php` : couverture ciblée et occurrence active réelle.

Frontend :

- `src/app/shared/components/reference-icon-picker/` : composant, template, styles, tests.
- `src/app/core/models/spell.model.ts`.
- `src/app/features/custom-content/spell-editor/spell-editor.{ts,html,spec.ts}` : composant partagé par les scopes officiel/personnel.
- `src/app/features/dnd-reference/components/temporary-effect-manager/effect-editor.model.ts` et `temporary-effect-manager.{ts,html,spec.ts}`.
- `public/assets/icons/reference-generic.svg` : pictogramme générique original.

## Migration et commandes

La migration complémentaire a été exécutée en développement. Elle conserve les identifiants existants, remplace le SERIAL par une identité PostgreSQL, repositionne sa séquence d’après le maximum existant, renomme les deux index uniques et ajoute les deux références avec leurs index. Elle ne modifie aucune donnée de personnage. La migration initiale déjà exécutée n’est pas réécrite. Le retour arrière automatique est volontairement interdit pour préserver les associations.

Pour un autre environnement, lors d’une livraison autorisée :

```bash
docker compose exec backend php bin/console doctrine:migrations:migrate --no-interaction
```

Vérifications reproductibles :

```bash
docker compose exec backend php bin/phpunit tests/Integration/ReferenceIconsTest.php
docker compose exec backend php bin/phpunit tests/Integration/GenericSpellEffectCastingTest.php tests/Service/TemporaryEffectDefinitionTest.php tests/Integration/TemporaryEffectsTest.php
docker compose exec frontend npm test -- --watch=false --include=src/app/shared/components/reference-icon-picker/reference-icon-picker.spec.ts --include=src/app/features/dnd-reference/components/temporary-effect-manager/temporary-effect-manager.spec.ts --include=src/app/features/custom-content/spell-editor/spell-editor.spec.ts
docker compose exec frontend npm run build
docker compose exec backend php bin/console lint:container
docker compose exec backend php bin/console doctrine:schema:validate
docker compose exec backend php bin/console doctrine:schema:update --dump-sql
git diff --check
```

Ne jamais appliquer le diff global avec `--force` : il contient des suppressions de tables DBAL hors périmètre. Le mapping ORM est valide ; la validation globale du schéma reste en échec sur ces divergences préexistantes. Aucun SQL résiduel concernant `reference_icon` ou les nouvelles colonnes/index d’icônes après migration.

## Recette fonctionnelle à effectuer dans le navigateur

Résultats automatisés observés le 13 décembre 2026 :

| Vérification | Résultat |
| --- | --- |
| `ReferenceIconsTest` | 5 tests, 398 assertions, succès |
| `GenericSpellEffectCastingTest` + `TemporaryEffectDefinitionTest` + `TemporaryEffectsTest` | 113 tests, 6 191 assertions, succès ; inclut l’inspiration bardique et la modification visuelle d’une occurrence active |
| Tests Angular du sélecteur, de l’éditeur d’effets et de l’éditeur de sorts | 34 tests, succès |
| Build Angular de production | Succès |
| `lint:container` | Succès |
| Routes | 4 routes de bibliothèque et PATCH visuel d’effet enregistrés |
| Mapping Doctrine | Valide |
| Synchronisation globale du schéma | Échec attendu sur les divergences préexistantes hors périmètre ; aucune divergence d’icônes |
| `git diff --check` | Succès |

Les tests d’intégration créent des tables temporaires sur leurs connexions et vérifient leur caractère temporaire. Aucun test ne nécessite de modifier les personnages de développement. Aucun test E2E navigateur ou déploiement de production n’a été réalisé.

Cette recette manuelle complète les tests automatisés ; elle n’a pas été exécutée en navigateur dans cette session. Utiliser des définitions de test et des images libres, sans modifier les personnages existants.

1. **MJ / sort personnel** : ouvrir « Mes créations », Sorts, puis une définition de test. Cliquer « Choisir une icône ». Vérifier l’aperçu générique, les cinq catégories, la recherche et les pages.
2. **Import** : choisir un petit PNG, saisir son nom et sa catégorie, puis importer. Vérifier la prévisualisation et l’absence d’association avant « Utiliser cette icône ». Sélectionner, enregistrer le sort, fermer et rouvrir : l’image doit persister.
3. **Doublon** : importer exactement les mêmes octets avec un autre nom. Le message indique que l’image existe déjà et permet de réutiliser sa référence. Aucun deuxième fichier n’est attendu.
4. **Validation** : tenter un SVG, un fichier texte renommé `.png`, une image de plus de 2 Mio et une image dépassant 1 024 pixels sur un axe. Chaque import doit échouer sans ajout à la bibliothèque.
5. **Recherche / remplacement / retrait** : rechercher une partie du nom sans respecter la casse, changer de catégorie, prévisualiser une autre image. Remplacer puis enregistrer. Retirer puis enregistrer : le sort retrouve le pictogramme générique.
6. **Réutilisation** : attribuer la même image à deux sorts de test. Retirer la référence du premier ne doit pas affecter le second.
7. **Officiel** : avec un administrateur, modifier l’icône d’un sort officiel. Avec un MJ ordinaire, consulter ce sort depuis le catalogue personnel : les contrôles d’édition restent désactivés. L’image demeure consultable. Ne pas modifier un personnage pour tester l’acquisition : ce cas est couvert en tables temporaires par le test automatisé.
8. **Effet lié** : ouvrir un effet de test associé au sort. Sans surcharge, le texte indique « Icône héritée du sort associé ». Choisir une autre image : le texte devient « Icône personnalisée ». La version mécanique affichée ne change pas. Recharger et vérifier la persistance.
9. **Retrait / héritage** : retirer la surcharge de l’effet : l’icône du sort réapparaît. Modifier l’icône du sort puis recharger la bibliothèque d’effets : le nouvel héritage apparaît. Retirer celle du sort : recharger, le générique apparaît.
10. **Effet indépendant** : créer un brouillon personnel, choisir une icône et recharger. Son icône propre persiste même sans source. Retirer la référence rétablit le générique.
11. **Brouillon mécanique** : modifier une description d’effet sans sauvegarder. Le sélecteur d’icônes doit être désactivé avec une explication. Annuler ou enregistrer réactive le sélecteur.
12. **Concurrence** : ouvrir le même effet dans deux onglets. Changer l’icône dans le premier, puis dans le second sans recharger. La seconde sauvegarde doit afficher un conflit, sans écraser la première.
13. **Clavier / affichage étroit** : parcourir les boutons, recherche, catégories et import au clavier ; vérifier les noms accessibles, le focus visible et le retour à l’éditeur. Vérifier les aperçus et la grille sur un écran étroit.
14. **Persistance** : après un redémarrage normal des conteneurs, l’image enregistrée doit rester visible. Ne pas utiliser `docker compose down -v`, qui supprimerait les volumes.

La protection de suppression (409), les références invalides, l’isolation entre propriétaires et la conservation des mécaniques d’une occurrence active sont aussi vérifiées automatiquement. L’interface de sélection n’expose pas de suppression globale des images.
