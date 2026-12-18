# Actions accordées (règles 2014)

Ce patch est incrémental par rapport à `jdr-action-icons-v2.patch`. Il conserve
l'action Attaquer habituelle et les icônes communes. Aucune nouvelle image n'est
nécessaire. La migration `Version20261218160000` crée deux colonnes JSON nullable.

## Configuration

- Référentiel officiel ou personnel → Capacités → Général → Actions accordées.
  Les traits raciaux, capacités de classe, sous-classe, choix, progressions et
  capacités rattachées à un don passent par le mécanisme d'attribution existant.
- Dons → Actions accordées : édition directe des actions gratuites ou conditionnelles.
  Pour un coût en ressource, rattacher une capacité au don dans les règles et
  utiliser la ressource liée à cette capacité.
- Choisir une action, l'activation, le coût (compteur lié, 0 = gratuit), la
  condition et l'effet supplémentaire. « Masquer la capacité parente » ne
  concerne que l'écran À mon tour et laisse les contrôles d'effets temporaires.
- Les règles de visibilité et permissions des éditeurs existants s'appliquent.
  Modifier les actions accordées d'une référence déjà utilisée est autorisé
  (les autres mécaniques verrouillées des dons restent verrouillées).
- Plusieurs origines pour la même action dans la même section produisent un seul
  bouton. La modale présente chaque origine et son éventuel coût séparément.
  L'action principale ordinaire reste accessible.
- Pour une attaque ou une bousculade accordée, préciser l'effet et la restriction :
  ce n'est pas forcément l'action Attaquer complète. L'attaque bonus accordée
  utilise un rappel textuel, pas la modale d'attaque principale avec son nombre
  d'attaques supplémentaires.

## Migration et vérification

Les associations sont initialisées sur les références officielles existantes :
Ruse, Évasion agile (Gobelin MPMM), Mains rapides du Voleur, Maître tacticien
(Conspirateur), Aigle (Totem), Défense patiente, Déplacement aérien, Maître des
boucliers et Expert de la charge. Le ki réutilise la ressource officielle
`ki-points` si celle-ci existe et si la capacité n'est pas déjà liée à une autre
ressource. Pas de modification des capacités ou dons personnels. Une référence
absente pendant la migration devra être configurée après son import via l'éditeur.

Après avoir appliqué les patches d'icônes, exécuter :

```bash
docker compose exec backend php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec frontend npm run build
docker compose restart frontend
```

Tests ciblés (si l'environnement de test Docker est configuré) :

```bash
docker compose exec backend php bin/phpunit tests/Service/CommonActionGrantSchemaTest.php
docker compose exec backend php bin/phpunit tests/Integration/ReferenceIconsTest.php --filter testCommonActionGrantConfigurationsPersistAndReachTheCharacterProfile
docker compose exec frontend npm test -- --watch=false
```

Contrôler avec un roublard (3 cartes bonus, plus de carte Ruse), puis un moine
(Foncer, Se désengager, Esquiver : un point de ki dépensé uniquement par clic
explicite dans la modale, impossible sans point). Vérifier que les compteurs
restent corrects après rafraîchissement. Tester un don et la disparition des
options d'une capacité non acquise ou masquée. Les associations sont modifiables
dans l'éditeur sans recompiler.

### Périmètre

Les conditions narratives (rage en cours, attaque déjà effectuée, bouclier,
etc.) et les effets supplémentaires (saut doublé, bonus de dégâts, etc.) sont
des rappels à appliquer à la table, pas des automatismes de combat. Seul le
coût des compteurs standards est consommé par l'interface existante de gestion
des ressources. Pas de consommation d'emplacements, de valeurs stockées ou
d'effets temporaires depuis une action accordée. Cela ne limite pas le nombre
d'actions bonus exécutées par tour : le joueur respecte les règles à la table.
