# Compagnons et invocations — Lot 1A : généralisation du bestiaire

Base de travail : commit 1860c06. En DEV, l'audit du 18 décembre 2026 a constaté
103 références, dont 89 blocs renseignés, 14 incomplets et aucune référence CUSTOM.
Ces chiffres ne valent pas inventaire de production.

## Décisions

- Conserver les tables et routes historiques \`beast\`, \`beast_feature\`,
  \`beast_natural_weapon\`, \`beast_habitat\`, \`character_seen_beast\`, ainsi que les
  IDs/slugs et noms de composants. Le référentiel est renommé Bestiaire dans l'UI.
- Deux nouveaux champs : \`creatureType\` (les 14 types canoniques D&D 2014),
  \`creatureSubtypes\` (liste d'identifiants facultatifs, ex. \`demon\`,
  \`shapechanger\`). Ils font autorité ; le type n'est plus édité dans le JSON
  de statistiques. Les anciennes fiches sont initialisées en \`beast\`, même
  si leur bloc est incomplet. Les anciens blocs ne sont pas réécrits en migration.
- Le serveur valide les types et sous-types, et interdit de reclasser une bête
  référencée par une observation ou une transformation active dans l'état de séance.
- Le catalogue du joueur reste exclusivement animal : références officielles ou
  personnalisées du MJ propriétaire de sa campagne. Même contrôle sur les
  observations individuelles et en bloc, l'activation d'une forme sauvage et la
  lecture de ses capacités actives. Les observations sont validées ensemble sous
  verrou sur les références. Les associations de traits respectent la visibilité
  du référentiel ; les imports historiques de bêtes ne modifient pas les autres types.
- Les nouveaux fichiers d'image sont écrits dans \`backend/var/media/beasts\`,
  via le volume persistant \`var/media\` déjà utilisé pour les icônes. Les
  anciens fichiers de \`public/uploads/beasts\` restent lisibles et supprimables.
  Les routes d'image ne rendent anonymement accessibles que les bêtes officielles ;
  une bête personnelle peut être affichée via le lien joueur habilité. Une ancienne
  image déjà présente sous le répertoire public (ou déjà mise en cache) n'est pas
  rendue rétroactivement privée par ce changement : déplacer les fichiers privés
  existants après contrôle du stockage de production. Aucun déplacement massif
  n'est réalisé par cette migration.
- Pas de nouvelles occurrences, de gestion de PV de créatures, ni de changement
  du moteur de sorts dans ce lot. Les profils Barlgura / familiers ne sont pas
  importés automatiquement. Les informations de combat encore non structurées
  (p. ex. affinités et actions bonus distinctes) seront abordées dans les lots suivants.

## Recette DEV

Après application du patch, vérifier avant migration les chiffres du catalogue,
puis migrer dans l'environnement de développement seulement :

\`\`\`bash
docker compose exec -T backend php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec -T database psql -U jdr -d jdr_companion -c "
SELECT creature_type, count(*) AS total, count(stat_block) AS profils_renseignes
FROM beast GROUP BY creature_type ORDER BY creature_type;"
docker compose exec -T backend php bin/phpunit tests/Service/WildShapeRules2014Test.php tests/Service/WildShapeSessionServiceTest.php tests/Integration/BeastAdministrationTest.php
docker compose exec -T frontend npm test -- --watch=false --include='**/beast-feature-manager.spec.ts' --include='**/feature-rule-manager.spec.ts' --include='**/feature-manager.spec.ts'
docker compose exec -T frontend npm run build
\`\`\`

Attendu sans modifications concurrentes : 103 références de type \`beast\`, 89
profils renseignés, aucune perte de données. Le test d'interface crée une fiche
incomplète de type fiend. Pour la recette manuelle :

1. Ouvrir le référentiel Bestiaire. Vérifier recherche, filtre de type, fiche
   animale connue (attaque, trait, habitat et image).
2. Créer une créature personnelle de test, type Fiélon, sous-type \`demon\`.
   Vérifier la sauvegarde, le filtre et si possible l'upload/remplacement d'image.
3. Vérifier que cette créature n'apparaît pas dans Forme sauvage, et que le
   loup ou autre bête observée fonctionne toujours (PV/attaques/traits).
4. Retirer la créature de test lorsqu'elle n'est plus nécessaire. Vérifier
   qu'une ancienne image demeure accessible via l'API.
5. Contrôler les permissions avec un autre propriétaire de campagne si possible.

Avant déploiement, vérifier la persistance du volume \`var/media\` et la sauvegarde
du bestiaire. La migration est additive, avec rollback volontairement interdit
pour ne pas convertir silencieusement les nouveaux types en bêtes.
