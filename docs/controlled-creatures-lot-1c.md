# Compagnons et invocations — Lot 1C : interface MJ / joueur

À appliquer après les lots 1A et 1B. Patch frontend uniquement : pas de nouvelle migration.

## Navigation

- MJ : fiche personnage, onglet **Créatures**. Depuis le tableau de bord de séance, le bouton **Gérer les créatures** ouvre ce même onglet dans un autre onglet du navigateur pour conserver le tableau de bord.
- Joueur : onglet **Créatures**, pour tous les personnages (pas seulement les druides ou lanceurs de sorts).
- Un composant Angular partagé gère les deux interfaces. Aucun appel de liste lors du chargement des autres onglets. Actualisation manuelle ou toutes les 15 secondes uniquement lorsque le panneau est monté et la page visible ; reprise lors du retour au premier plan. Le catalogue n'est chargé qu'à l'ouverture du formulaire d'attribution MJ.

## Utilisation

Le MJ attribue un groupe en renseignant son nom, son origine, son type (invocation / compagnon / créature contrôlée) et, si nécessaire, sa durée indicative. Un groupe peut comporter plusieurs entrées de bestiaire. Pour chaque entrée, sélectionner la fiche, la quantité, le contrôle initial et éventuellement un nom, une apparence, une personnalité. Le MJ peut choisir les PV moyens ou saisir un total de dés physiques par individu, avant le modificateur de Constitution. La quantité totale maximale est 64. Aucun sort, ressource ou emplacement n'est consommé.

Les cartes présentent les PV individuels et la présence / le contrôle. Sélectionner une créature pour ouvrir sa fiche (sur mobile, le détail est amené à l'écran), avec CA, PV de référence, caractéristiques et modificateurs, vitesses, sens, attaques et capacités. Illustration mécanique de référence : le texte d'apparence ne change pas encore l'image ni le profil. Les anciennes règles textuelles importées non couvertes par les actions/traits structurés restent lisibles. Pas de transformation automatique du familier, de lancement de dés, de gestion de résistances ni de consommation de ressources propres à une créature.

Pour modifier les PV : choisir la carte, saisir un montant, puis dégâts, soins ou remplacement des PV temporaires. Le montant 0 est seulement accepté pour les PV temporaires. Aucun effet sur les PV du personnage. À 0 PV, la fin de la créature reste manuelle. Rappel / renvoi disponibles selon les droits retournés par le serveur. Seul le MJ peut changer le contrôle. Une confirmation est demandée pour terminer une créature ou un groupe. Les créatures dont le joueur perd le contrôle ne montrent plus leurs statistiques, leur illustration ni leurs PV.

## Synchronisation

L'API sert de source de vérité. Les révisions retournées par le serveur sont envoyées à chaque mutation. Une actualisation en vol est annulée avant une écriture et les écritures sont bloquées le temps de la réponse. En cas de conflit, actualiser la liste et demander une nouvelle décision utilisateur ; pas de répétition automatique d'un dégât. Une confirmation de fin est annulée si le groupe change entre-temps. En cas de lecture indisponible, masquer les anciennes créatures (informations potentiellement obsolètes) jusqu'à une actualisation réussie. La création utilise le même UUID si le formulaire n'a pas changé : après une réponse réseau incertaine, réessayer sans modifier le formulaire ni changer d'onglet. Les opérations du joueur respectent les restrictions de séance et les permissions retournées par le backend.

## Recette différée (DEV)

Exécuter les tests du lot 1B et la recette manuelle du lot 1A avant la livraison complète. Pour le frontend :

```bash
docker compose exec -T frontend npm test -- --watch=false \
  --include='**/controlled-creature-draft.spec.ts' \
  --include='**/controlled-creatures.spec.ts' \
  --include='**/character-detail.spec.ts' \
  --include='**/player-portal-readonly.spec.ts' \
  --include='**/session-characters-dashboard.spec.ts'
docker compose exec -T frontend npm run build
```

Scénarios à vérifier :
1. Attribuer huit loups au MJ, puis ouvrir le portail du personnage : huit cartes, dégâts et soins d'un seul loup, PV des sept autres et du PJ inchangés. Consulter les attaques et capacités.
2. Attribuer un profil de compagnon avec un nom, une apparence et une personnalité. Renvoyer puis rappeler ce compagnon ; fermer et ouvrir une autre séance : identité et PV conservés.
3. Attribuer un démon (créer d'abord sa fiche dans le bestiaire si elle n'existe pas). Donner le contrôle au MJ ou le rendre indépendant : le joueur conserve la présence et le nom sans pouvoir modifier les PV ; le MJ conserve la fiche complète.
4. Essayer de finir un groupe alors qu'un individu échappe au joueur. Vérifier les conflits si joueur et MJ sont ouverts simultanément, les confirmations, et la consultation d'une séance fermée.
5. Contrôler les onglets et la fiche détaillée sur téléphone et PC. Aucun appel de ces endpoints si le panneau Créatures est fermé.

Le build Angular et les tests Vitest nécessitent le dépôt complet et ses dépendances. Les fonctions de validation TypeScript pures ont été exercées avec Node 24, et les fichiers TypeScript ont été analysés syntaxiquement ; cela ne remplace ni la compilation des templates Angular ni les tests du navigateur.
