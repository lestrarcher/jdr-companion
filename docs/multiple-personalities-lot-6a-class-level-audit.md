# Personnalités multiples — Lot 6A : classes, sous-classes et niveaux par build

Date : 29 décembre 2026. **Audit et propositions uniquement ; validation humaine requise avant implémentation.**

## 1. Résumé et état vérifié

Dépôt examiné : `feature/multiple-personalities`, HEAD `42261d4` (`Merge origin/main into feature/multiple-personalities`). Arbre initial propre. Ce document est le seul changement demandé et réalisé. Aucune migration générée/exécutée, aucun changement de code métier, aucune écriture de données applicatives, aucun commit/push ni accès à la production.

Le [lot 0, section 5](multiple-personalities-lot-0-audit.md#5-modèle-cible-proposé-et-répartition-des-données) reste pertinent pour séparer identité physique et construction. Certaines propositions sont toutefois dépassées par les décisions suivantes : les PV et dés de vie doivent utiliser `physicalReferenceBuild`, **sans nouvel historique physique indépendant** ; les scores, historiques, dons, ASI et certaines acquisitions de capacités sont déjà rattachés aux builds. Les réserves magiques partagées restent à définir, pas à inventer dans le transfert des classes.

**Conclusion : le transfert des lignes est simple ; son activation fonctionnelle ne l'est pas.** Conserver leurs ID permet de préserver les FK magiques. En revanche, changer seulement `getClassLevels()` ferait varier les PV, les dés de vie, les droits magiques et les synchronisations avec la personnalité active. Les choix de formation encore partagés empêchent déjà deux builds de même classe de faire des choix différents. Il faut préparer ces dépendances en petits lots, puis déplacer les niveaux avec les adaptations physiques et SQL indissociables.

### Vérifications locales en lecture seule

Requêtes `SELECT` via `docker compose exec -T backend php bin/console dbal:run-sql`, sur la connexion locale habituelle. Consultation de `pg_constraint` et `pg_indexes`, pas de correction de schéma.

| Contrôle | Résultat observé |
|---|---:|
| Personnages / builds | 27 / 27 |
| Lignes `character_class_level` | 216 |
| Migrations enregistrées | 169 |
| Références default/active/physical absentes ou appartenant à un autre personnage | 0 |
| Personnages dont active ou physical diffère de default | 0 |
| Gains PV absents / paires gain-méthode incohérentes | 0 / 0 |
| Positions hors 1–20 / historiques non contigus depuis 1 | 0 / 0 |
| Sous-classes appartenant à une autre classe | 0 |
| Acquisitions de sorts / choix avec `opportunity_level_id` / substitutions | 162 / 16 / 0 |
| Acquisitions de sorts dont le niveau appartient à un autre personnage | 0 |

Ces contrôles ne prouvent pas tous les invariants de progression : cohérence de chaque méthode PV, unicité historique de sous-classe par classe, budgets ASI et provenances restent à contrôler dans la préparation de migration. La base présente uniquement le cas initial à un build ; elle ne prouve aucune indépendance entre personnalités.

Les **104 tests / 6 694 assertions** et l'absence de migration en attente sont l'état validé fourni dans la demande, pas une nouvelle exécution de ce lot. Aucun test applicatif exécuté pendant l'audit. Les écarts historiques ORM/DBAL n'ont pas été réévalués ni modifiés.

## 2. Modèle actuel et invariants

### 2.1 Niveaux

[`CharacterClassLevel`](../backend/src/Entity/CharacterClassLevel.php) représente **un niveau acquis**, pas un compteur par classe :

- PK entière `id`, `character_id` obligatoire, `character_class_id` obligatoire, `subclass_id` nullable.
- `position` globale dans la progression du personnage, de 1 à 20 dans le constructeur.
- `hitPointGain` brut sans Constitution ; `hitPointGainMethod` ; `acquiredAt` immuable par l'API actuelle. Les deux champs PV peuvent être nuls pour l'historique ancien.
- Validation PHP de l'appartenance de la sous-classe et du gain selon le dé/méthode. `FirstLevel` n'est valable qu'en position 1 et au maximum du dé ; `Average` utilise `intdiv(hitDie, 2) + 1`.
- Le constructeur fixe le propriétaire mais ne s'ajoute pas à sa collection : les appelants font aussi `addClassLevel()`.
- Pas de repository personnalisé déclaré dans l'attribut `ORM\Entity`. [`CharacterClassLevelRepository`](../backend/src/Repository/CharacterClassLevelRepository.php) est un `ServiceEntityRepository` sans méthode métier active. [`CharacterClassLevelRuleRepository::findForClassLevel`](../backend/src/Repository/CharacterClassLevelRuleRepository.php) consulte les règles de catalogue : ce n'est pas le stockage des niveaux acquis.

État SQL observé :

| Élément | Définition actuelle | Adaptation proposée |
|---|---|---|
| PK | `character_class_level_pkey (id)` | Inchangée |
| Propriétaire | `fk_785747891136be75`, Character, `ON DELETE CASCADE` | FK `build_id` vers CharacterBuild ; politique de suppression protégée au niveau métier |
| Classe | `fk_78574789b201e281`, `ON DELETE RESTRICT` | Inchangée |
| Sous-classe | `fk_78574789e190b699`, `NO ACTION` implicite | Conserver la protection ; ne pas remettre l'ancien `SET NULL` |
| Unicité | `uniq_character_level_position (character_id, position)` | `UNIQUE (build_id, position)` |
| Index simples | propriétaire, classe, sous-classe | Remplacer celui du propriétaire ; préserver les deux autres |
| Contraintes métier SQL | Pas de CHECK sur positions/gains dans les contraintes observées | Ne pas prétendre qu'elles existent ; éventuels CHECK à décider après précontrôle |

Les FK entrantes observées sont `character_spell_acquisition.class_level_id`, `character_spell_choice.opportunity_level_id` et `character_spell_substitution.class_level_id`, **toutes RESTRICT**. Elles doivent conserver exactement les mêmes cibles. Des provenances JSON et positions acquises existent également sans FK de niveau : les rechercher et préserver ne se limite pas à `pg_constraint`.

### 2.2 Character et CharacterBuild

[`Character`](../backend/src/Entity/Character.php), collection `classLevels` : `OneToMany(mappedBy: character)`, cascade persist/remove, orphanRemoval, ordre par position. Les méthodes `addClassLevel`, `removeClassLevel`, `getTotalLevel`, `getLevelInClass`, `getNextLevelPosition`, `getSubclassFor` lisent cette collection. `addClassLevel` contrôle le propriétaire et les positions dupliquées ; `removeClassLevel` retire la ligne de la collection, ce qui peut entraîner une suppression au flush. `getNextLevelPosition` vaut count + 1 : il suppose une progression contiguë. `getSubclassFor` retient la dernière sous-classe non nulle rencontrée.

`getProficiencyBonus()` vaut `2 + intdiv(max(1, totalLevel) - 1, 4)` ; le fallback actuel à +2 pour zéro niveau doit rester explicite dans les previews. Le niveau d'un build ne sera jamais la somme de tous les builds.

[`CharacterBuild`](../backend/src/Entity/CharacterBuild.php) possède déjà identité, portrait, statut draft/ready/archived, version optimiste, historique, scores, dons et ajustements. Son constructeur crée les six scores et s'enregistre dans `Character::builds`, mais **ne crée aucun niveau et n'attribue aucun équipement**. Character crée son build initial et initialise les trois références. Les setters de références vérifient l'appartenance via `addBuild` ; ils n'imposent pas de statut prêt ni de complétude.

Les FK des trois références utilisent `ON DELETE SET NULL`, et celle de Build vers Character `CASCADE`. Il n'existe pas ici de service de suppression/bascule sécurisée de build. Supprimer un build référencé ne doit pas laisser les services avec une référence nulle : préférer l'archivage, ou exiger un remplacement explicite et valide. La version optimiste d'un build ne garantit pas, à elle seule, une incrémentation lors d'une insertion dans sa future collection de niveaux.

**Cible proposée :** déplacer la collection et les méthodes de calcul vers CharacterBuild ; maintenir les getters usuels de Character comme façade du build actif. Les écritures et previews doivent recevoir le build concerné. `CharacterClassLevel::getCharacter()` peut rester une dérivation de `getBuild()->getCharacter()` pour les droits physiques, mais ne doit plus suffire à autoriser une opération portant sur un niveau.

### 2.3 Migrations antérieures à préserver

| Migration | Rôle utile pour le prochain transfert |
|---|---|
| `Version20260906201605` | Création historique des classes acquises ; son ancienne unicité et sa suppression de sous-classe ont ensuite changé |
| `Version20260906231737` | Position globale, `acquired_at`, unicité personnage/position et sous-classe protégée |
| `Version20260908000805` | Gains PV et méthodes nullable |
| `Version20261017120000`, `Version20261020120000`, `Version20261020130000` | FK magiques vers les ID de niveaux |
| `Version20261222010000` | Builds et initialisation des trois références |
| `Version20261223010000` | Scores et historique déplacés vers le défaut, ID des scores conservés |
| `Version20261223020000`, `Version20261223030000` | Dons/ASI, puis ajustements narratifs corps OU build |
| `Version20261223040000` | Choix et droits historiques par portée, FK composite build/personnage, index partiels de slots et remplacements |

La dernière migration refuse les provenances ambiguës : réutiliser cette discipline, pas une attribution arbitraire. Ne réécrire aucune de ces migrations, notamment celles issues des aptitudes d'historiques.

## 3. Cartographie et portée des consommateurs

Légende : **A** build actif pour la projection courante ; **E** build explicitement désigné et appartenant au Character ; **P** build de référence physique ; **T** tous les builds, y compris inactifs ; **C** personnage physique, avec state de session explicite si nécessaire. Une ligne à plusieurs portées doit séparer ces responsabilités, pas choisir un getter unique.

Les chemins ci-dessous sont relatifs à `backend/src/Service/`, sauf indication. Les méthodes citées permettent de retrouver les passages indépendamment des déplacements de lignes.

### 3.1 Construction, capacités et formations

| Fichier / méthodes | Portée cible | Constats et adaptations |
|---|---|---|
| `Entity/CharacterClassLevel`, `Entity/CharacterBuild`, `Entity/Character` ; méthodes du §2 | E ; façade A | Unicité et niveau total locaux au build ; propriétaire physique dérivé |
| `CharacterBuilderService::create` ; `Controller/CharacterBuilderController` previews | C + E initial | Crée Character, scores/race, premier niveau, formations et équipement dans la transaction ; ne pas réutiliser ce parcours pour créer une personnalité |
| `CharacterLevelUpService::levelUp`, `trainingOptions`, `resolveSubclass`, `applyAdvancementChoice`, `applyFeat` | E + P/C pour effets | Toute la transaction doit conserver le même build ; les snapshots, ASI, formations, sorts et choix ne sont pas indépendants aujourd'hui |
| `CharacterLevelUpOptionsService::getOptions/serializeClassOption`, `CharacterLevelUpRequestResolver::resolve` ; `Dto/LevelAdvancementSelection`, `Dto/LevelUpSpellChoices` | E, A par défaut public | Niveau 20, options, prérequis et validation finale dans le même contexte ; le contrat n'identifie pas actuellement le build attendu |
| `CharacterMulticlassEligibilityService::missingRequirements/meetsRequirements` | E | Contrôle classe cible et classes déjà acquises, avec caractéristiques du même build ; première classe du build distincte d'un premier personnage |
| `CharacterAbilityCalculator::calculate/calculateAll/calculatePermanentValue` | E + C | Paramètre build déjà présent pour scores/dons/ajustements ; race/objets restent communs ; effets de capacités dépendent du resolver à compléter |
| `CharacterAbilityCalculator::spellStatistics` | E pour construction ; A runtime | Ne reçoit pas de build et utilise bonus de maîtrise/getters Character ; ne pas confondre avec `calculate(..., build:)` |
| `CharacterFeatureResolver::resolve/applicableRules/acquisitionRules/isRuleApplicable` | E + C ; A par défaut | Accepte build, mais classes/niveaux et historique continuent à lire Character ; corriger toutes les branches, y compris seuils raciaux et dons |
| `CharacterFeatureChoices::preview/previewLevel/applyLevel/write/regularize` | E + C pour choix communs | Historique déjà filtré par portée ; fingerprint, position acquise et previews de niveaux encore globaux. `applyLevel` doit dériver le build du niveau |
| `FeatureChoiceReader::history/evaluate/replacementAllowed/reasons/selectedRules/isBuildScoped` | E + C | Classes/sous-classes et faits magiques encore globaux ; un même grant et une même position peuvent exister dans plusieurs builds |
| `Dto/CharacterFeatureReadContext::read/rulesFor` | E, contexte distinct pour P | `read` capture A ; `rulesFor` rejette déjà un build différent. Le calcul physique doit demander P et résoudre séparément si le cache est incompatible |
| `CharacterProficiencyResolver::resolve/resolveBase/isApplicable` | E + C | Formation initiale/multiclassage déterminée par position ; choix persistés encore globaux |
| `CharacterTrainingResolver::applicable/languageRequirements/resolve`, `CharacterTrainingPresenter::choices/options/resolved` | E + C | Langues, expertises, historique, règles de classe et capacités doivent partager le contexte |
| `CharacterTrainingService::apply/applyChoices`, `CharacterProficiencyChoiceService::replaceChoices` | E + C selon source | Le remplacement parcourt les choix du Character et supprime ceux de la même règle : contamination entre deux builds de même classe |
| `Entity/CharacterProficiencyChoice`, `CharacterLanguageChoice`, `CharacterExpertiseChoice`, `CharacterProficiencySubstitution`, `CharacterManualGrant` | E ou C selon provenance | Contraintes et collections actuelles centrées sur Character ; les sources raciales restent communes, provenance manuelle ambiguë à arbitrer |
| `CharacterPostRestChoices` et état des choix renouvelables | E ou C selon source | Niveau/formation et state commun : même problème de collision, même si les niveaux ne sont lus qu'indirectement |
| `CharacterFeatureIcons`, `CharacterActionResolver` | A, E pour preview | Icônes, déblocages d'actions et options doivent suivre les capacités et niveaux concernés |

### 3.2 Calculs physiques, combat et états

| Fichier / méthodes | Portée cible | Constats et adaptations |
|---|---|---|
| `CharacterHitPointCalculator::calculate` | P + C | Gains, Constitution effective, total de niveaux, bonus de capacités/dons et scaling par classe doivent tous provenir de P |
| `CharacterHitPointStateService::baseMaximum/effectiveMaximum/synchronize` | P + C/session | Conserver ajustement de maximum, épuisement, PV temporaires et clamp ; pas de soin à la bascule |
| `CharacterSessionStateFactory::create/createHitDice` | P pour PV/dés ; A pour autres droits | Initialisation des dés encore construite depuis Character ; une seule réserve physique par type de dé |
| `CharacterSessionStateSynchronizer::snapshot/levelUpHitPointDelta/synchronizeAfterLevelUp/hitDiceMaximums` | P pour physique ; E pour progression ; C/session pour réserves | Applique aujourd'hui les deltas à tous les states du personnage ; distinguer explicitement level-up de P et d'un autre build |
| `CharacterRestService::restoreHitDice/applyLongRest` | P + C/session | Types, maxima et récupération basée sur la moitié du niveau total doivent utiliser P ; ressources/slots nécessitent une politique séparée |
| `PlayerCharacterStateUpdater::merge` | P pour bornes PV/dés ; C/session | Consomme les maxima de `snapshot` ; vérifier que le serveur n'accepte pas un pool inventé par A |
| `Controller/CharacterHitPointController::resolveUpdates` | P par défaut ; E pour édition historique explicite | Indexe les niveaux par position seulement : devient ambigu. Distinguer correction des gains du build de calcul des PV physiques |
| `CharacterArmorClassCalculator`, `CharacterWeaponCalculator`, `CharacterNaturalAttackCalculator`, `CharacterMovementCalculator` | A + C | Compétences, bonus de maîtrise et passifs de A ; équipement et race du corps. Ne pas les router vers P sous prétexte qu'ils sont physiques |
| `CharacterRollModifierCollector`, affinités et projections d'effets | A + C ; E si simulation | Consommateurs indirects des scores/bonus/capacités, pas propriétaires de niveaux |
| `WildShapeSessionService`, `ShepherdInvocation`, `CharacterAction/CharacterArcaneRecoveryActionService`, `Controller/PublicDivineSmiteController`, `PactTomeLibrary` | A pour droits ; C/session pour occurrences/objets | Ne pas supprimer transformation, créature ou livre physique en changeant les classes |
| `Dto/TemporaryEffectContext::classLevel` | Build du contexte de calcul à préciser | Lit actuellement les niveaux courants de la cible. Maintenir les snapshots d'effets existants ; décider les recalculs dynamiques après bascule |
| `ItemInfusions::classLevel/apply/view`, `ItemInfusionArmorEffects::resolve/itemProperties` | E du créateur pour provenance ; C pour objet | Les requêtes comptent les niveaux par `creator_id`. Le choix a déjà un `build_id` : ne pas sommer tous les builds ni prendre celui du porteur |

**Constat central :** la recherche de `getPhysicalReferenceBuild` dans `backend/src` ne trouve que sa déclaration dans Character. Aucun de ces calculs ne l'utilise encore.

### 3.3 Magie, ressources et progressions

| Fichier / méthodes | Portée cible | Risque concret |
|---|---|---|
| `CharacterSpellAccessResolver`, `CharacterSpellAcquisitions::options/levelUpStatus/acquire/initialize`, `AdvancedSpellChoices` | E ; A pour accès courant | Historique filtré par personnage/politique et classe, pas personnalité. Préserver la FK de niveau ne suffit pas à isoler les quotas |
| `CharacterLevelUpSpells::apply`, `CharacterLevelUpSpellPreview`, `CharacterSpellInitializationPreview` | E du niveau | Le niveau permet de retrouver C mais l'appel suivant perd le contexte du build ; previews ajoutent temporairement une ligne à Character |
| `CharacterSpellSubstitutions::history/substitute`, `SpellSubclassGrants::substitution` | E + C pour autorisation | Vérification `level->getCharacter() === character` insuffisante ; SQL `l.character_id` disparaîtra ; fenêtres/remplacements doivent rester dans le build |
| `CharacterFeatureSpellService::synchronize/status/choose/applicable` | E + C selon source | Les acquisitions sont `(character_id, grant_id)` ; synchroniser un autre build peut désactiver les sorts du premier |
| `FeatureSpellGrantReconciler::prepare/reconcile`, `FeatureSpellGrantConfiguration` | T pour bénéficiaires, E pour acquisition, C/session pour réserves | Réconciliation après édition de catalogue : ne pas ignorer les builds inactifs ni synchroniser seulement A |
| `PlayerSpellDirectory::forCharacter`, `PlayerSpellManagement`, `CharacterFeatureSpellCastingResolver` | A + C | Droits du build, sorts d'objets physiques ; ne pas exposer tous les sorts de tous les builds |
| `CharacterSpellPreparation::plan/update/confirm` | E + session | State `preparedSpells[policyId]` : deux builds partageant la politique entrent en collision |
| `CharacterSpellSlotCalculator::calculate/spellcastingClasses/pactSlotLevel` | E pour capacité théorique | Ne pas confondre capacité d'incantation du build et maximum de la réserve partagée |
| `CharacterSpellSlotStateService::effectiveMaximums`, `CharacterResourceResolver::resolve/resolveMaximum`, snapshots/restes | C/session pour état, E pour droits, politique de partage à valider | Slugs communs `spell-slot-N`, Pact Magic et autres ressources ; maxima dépendants de niveaux/bonus/CON peuvent écraser les consommations à la bascule |
| `CharacterSpellCastCommandValidator`, exécuteur/éligibilité/disponibilité, métamagie et reçus | A capturé sous verrou + C/session | Appels indirects aux résolveurs ; préserver consommations et reçus, refuser une commande préparée pour un autre build |
| Progressions attribuées, valeurs/maxima atteints, `synchronizeProgressionAssignment` | C + session | Ne pas dupliquer les jauges ; leurs capacités et modificateurs communs se composent avec le build demandé ; aucune session implicite |

### 3.4 Administration, API, équipement et frontend

| Fichier / méthodes | Portée cible | Adaptation / garantie |
|---|---|---|
| `CustomReferenceFeatureRuleService`, `CustomReferenceResourceRuleService` : usages, `countCharacters`, mutations | T + C | Remplacer les EXISTS sur `l.character_id` par jointure build ; compter les personnages distincts, pas les builds |
| `CustomReferenceCatalogueService::hasReferences`, `AdminReferenceCatalogue` | T | Le garde ORM parcourt toutes les FK sans filtre actif : conserver cette propriété. Les classes/sous-classes n'ont pas de DELETE générique dans le service actuel |
| `Catalogue/FeatureChoiceCatalogue::run` | T, par build admissible | Capture aujourd'hui les droits de sous-classe par personnage puis écrit `active_build_id` ; futur groupement par build, sinon acquisition attribuée à la mauvaise personnalité |
| `Repository/CharacterRepository`, `CharacterClassLevelRepository`, `CharacterClassLevelRuleRepository` | C / E / catalogue | Pas de jointure DQL actuelle sur `Character.classLevels` retrouvée dans les repositories ; adapter les éventuels nouveaux accès, ne pas déplacer les règles de catalogue |
| `Controller/CharacterController`, `CharacterProfileSerializer::serialize/serializeForDashboard/serializeClassSummary` | C + A ; P pour bloc PV | `classLevels`, `classSummary`, `totalLevel`, `proficiencyBonus` doivent rester cohérents entre eux ; ne pas réutiliser le résumé actif pour les dés physiques |
| `CharacterSessionStateSerializer::serializeProjection`, `Controller/CharacterSessionStateController` | C/session + A + P | Dashboard et portail partagent les mêmes frontières ; conserver Character ID, token, participation et révision du state |
| `Controller/CharacterLevelUpController`, `CharacterTrainingController`, contrôleurs de choix/caractéristiques | E, A par défaut public | Vérification de l'appartenance, contexte relu sous verrou, protection contre changement de build entre preview et POST |
| `StartingEquipmentGrantService::grantForCreation`, `StartingEquipmentPreview`, `StartingEquipmentMasteryResolver` | C pour attribution ; E initial pour sélection | Unique reçu physique ; jamais appelé par création d'un build, level-up, multiclassage ou bascule |
| `frontend/.../core/services/character-api.service.ts`, `character-builder-api.service.ts` | DTO A/P séparés | Types de niveaux et résumés existants à préserver ; ajouter le contexte nécessaire plutôt que changer leur sens silencieusement |
| `frontend/.../core/mappers/character-api.mapper.ts` | A pour nom/classes ; P pour dés | **Recalcule actuellement les maxima de dés depuis `profile.classSummary`**, avec `current = storedPool?.current ?? maximum` : adaptation indispensable avant bascule |
| `frontend/.../core/services/character-state.service.ts` ; portail `character-vitals`, `hit-point-breakdown` | C/session + P | Dépenses et affichages des dés/PV doivent utiliser la réserve physique, pas les niveaux actifs |
| `campaign-characters` : composants `character-roster`, `character-profile` ; `character-detail` et `character-sheet` ; `player-level-up` ; portail `player-turn`, `player-portal` | A ou E ciblé | Affichage des niveaux, attaques supplémentaires, options de progression et capacités du build courant |
| `control-dashboard/components/session-characters` : `available-characters`, `active-character-card` | A + C/session | Résumés MJ dérivés de `classLevels` ; conserver les identifiants physiques, participation et états de session |
| `campaign-characters/character-hit-point-history` | P ou E explicitement édité | Construit les entrées depuis `character.classLevels` : ne pourra pas éditer automatiquement le physique si ce tableau est actif |
| `character-spellbook/spell-substitutions.ts`, services API magiques | E | `classLevelId` doit être contrôlé côté serveur contre le build, pas seulement contre le personnage |

Les consommateurs indirects de bonus de maîtrise incluent jets d'attaque, statistiques de sorts, ressources, capacités et modificateurs de profil. Ils ne doivent pas recevoir le bonus de P par commodité : le bonus général est celui de la construction concernée, tandis que le calcul d'un bonus aux PV utilise le contexte P.

## 4. Risques, dépendances et écarts après intégration de main

### R1 — Un paramètre build ne garantit pas encore un calcul entièrement explicite

[`CharacterFeatureResolver::isRuleApplicable`](../backend/src/Service/CharacterFeatureResolver.php) utilise `$build->hasFeat` mais encore `$character->getBackground()`, `getTotalLevel`, `getLevelInClass`, `getSubclassFor`. [`FeatureChoiceReader`](../backend/src/Service/FeatureChoiceReader.php) filtre l'historique par build, mais calcule prérequis, niveaux et certains faits de sorts depuis Character. Le fingerprint de `CharacterFeatureChoices::preview` inclut l'ID du build mais le niveau global actuel.

Conséquence : `CharacterAbilityCalculator::calculate(..., build: P)` ne suffit pas pour garantir les **effets de capacités** de P. Compléter le chemin, sans basculer temporairement `activeBuild` pour simuler un calcul : cela polluerait collections, caches, synchronisations et contexte transactionnel.

Les prérequis de multiclassage sont explicitement automatisés. Pour les dons, les chemins inspectés valident notamment visibilité, disponibilité de l'ASI/don au niveau de classe, répétabilité, caractéristique autorisée et complétude du choix ; ils ne constituent pas un moteur générique de tous les prérequis textuels D&D. Préserver ces contrôles sur E, sans inventer ni annoncer une validation supplémentaire. Les prérequis structurés des options de capacités (`classLevels`, `subclasses`, `features`, `feats`, `spellsKnown`) sont traités séparément par `FeatureChoiceReader`.

### R2 — Aptitudes d'historiques : frontière à compléter

L'intégration de main a ajouté le cas historique au resolver, mais sa lecture n'utilise pas `$build->getBackground()`. De plus, `FeatureChoiceReader::isBuildScoped` énumère classe, sous-classe, don, race et progression, **pas historique** ; une future règle de choix issue d'un historique serait rejetée comme ambiguë. La migration de portée antérieure ne traitait pas cette source non encore présente.

Les aptitudes fixes et le filtrage de visibilité existants doivent rester inchangés pour un personnage ordinaire. Ne pas prétendre que des choix génériques d'historiques sont déjà totalement supportés. Compléter le classement de provenance avant de les introduire ; refuser les acquisitions anciennes dont la source ne peut être démontrée.

### R3 — Formations : blocage structurel pour l'indépendance complète

Les unicités de `CharacterProficiencyChoice` et `CharacterExpertiseChoice` sont personnage/règle/définition ; celle de `CharacterLanguageChoice` est personnage/source/langue. Deux builds utilisant la même règle partagent donc leurs sélections. `replaceChoices` peut retirer le choix du premier en modifiant le second. Le level-up appelle ces services et exige les nouveaux choix complets ; les laisser tels quels ne produit pas une progression indépendante.

**Dépendance préalable recommandée :** scoper acquisitions et substitutions selon provenance, garder les sources communes et leurs ID, puis accepter un build explicite dans lecture/écriture. La portée des attributions manuelles et des sources mixtes doit être décidée, pas inférée d'un libellé. Cela ne nécessite pas de refaire le catalogue des maîtrises.

### R4 — PV et dés : ensemble indissociable du transfert effectif

Le maximum doit utiliser les gains, niveaux, Constitution effective, dons/ASI et effets PV de P, plus les effets communs pertinents et le contexte de progression explicite. Garder `maximumValue = null` si un gain historique manque ; ne pas recalculer arbitrairement ce gain.

Le level-up calcule un delta brut/Constitution puis `synchronizeAfterLevelUp` le répercute sur tous les états. Pour E différent de P : ne pas appeler le calcul de delta physique ni appliquer une augmentation de PV/dés. Les gains propres à E sont néanmoins enregistrés pour son historique. Il faut aussi empêcher la synchronisation magique finale de plafonner les PV selon A.

Le repos, les maxima utilisés par le PATCH serveur, les projections et le mapper Angular doivent employer la même référence. **Une correction backend seule ne protège pas l'affichage** : le mapper ferait apparaître une réserve pleine de nouveaux dés et masquerait les anciens pools. Prévoir une projection physique dédiée des maxima ; conserver les valeurs courantes par type de dé. Aucun changement de state à la simple bascule.

### R5 — Magie et réserves : stockage transférable, activation non isolable sans décision

162 acquisitions de sorts et 16 liens de choix de sorts locaux pointent déjà vers les niveaux. Leur conservation est obtenue en changeant seulement le propriétaire de ces lignes. Mais `CharacterSpellAcquisition` contrôle aujourd'hui seulement le personnage ; `CharacterSpellSubstitutions` et les quotas utilisent aussi des historiques communs. Deux builds de même classe/politique peuvent se lire ou remplacer mutuellement.

`CharacterFeatureSpellService::synchronize` désactive les acquisitions qui ne correspondent plus aux grants applicables du Character. Il est appelé **dans le level-up**, après flush, et dans les corrections de choix. Le laisser inchangé pour un build non actif ou une bascule peut retirer des droits d'un autre build. Les préparations indexées par policy ID ont le même problème.

Les ressources restent des valeurs communes par slug. `synchronizeResources` initialise les nouvelles au maximum et plafonne celles existantes ; `synchronizeAfterLevelUp` applique des deltas. Changer les niveaux actifs peut donc créer/recharger/plafonner une réserve, même sans réécrire son modèle.

**Frontière proposée :** un lot technique de transfert peut rester limité aux personnages à un build, tant que les opérations multi-build non sécurisées ne sont pas exposées. Pour autoriser ensuite un level-up multi-build complet, il faut au minimum l'isolation des acquisitions magiques dépendantes et une politique de maxima/consommations partagés. Ne pas supprimer silencieusement les synchronisations ou ignorer les choix de sorts pour contourner ce blocage. Cette restriction transitoire nécessite validation ; elle ne satisfait pas, à elle seule, l'objectif final des cinq personnalités.

### R6 — SQL, catalogue et effets créés par une autre personnalité

Requêtes runtime avec dépendance directe à `character_class_level.character_id` : `CustomReferenceFeatureRuleService`, `CustomReferenceResourceRuleService`, `Catalogue/FeatureChoiceCatalogue`, `SpellSubclassGrants`, `ItemInfusionArmorEffects`. Requêtes jointes par ID de niveau mais insuffisamment filtrées : `CharacterSpellAcquisitions`, `FeatureChoiceReader`. Adapter également les listes de tables verrouillées, sans changer arbitrairement leur ordre.

Pour les usages de catalogue, joindre Build et compter tous les builds, puis dédupliquer Character si l'API compte des personnes. Pour les droits historiques, grouper par build et non par Character ; une somme de niveaux répartis entre personnalités ne débloque rien.

Les imprégnations ont une provenance de choix pouvant désigner un build inactif. Calculer leur puissance depuis les niveaux du créateur actif ou ceux du porteur serait incorrect. Décider si leur puissance reste figée ou suit le build d'origine et si elles persistent à la bascule ; ne pas transformer une décision de persistance en suppression automatique d'inventaire.

Les FK de classe/sous-classe restent protectrices même pour un build inactif. Le service de catalogue ne propose pas aujourd'hui de suppression générique de ces deux types. Un futur garde doit regarder T et toutes les acquisitions, pas seulement `Character::getClassLevels()`. La suppression d'un niveau/build peut être bloquée par les FK magiques RESTRICT : ne pas les convertir en CASCADE pour faire passer l'opération.

### R7 — Création physique et équipement initial

[`CharacterBuilderService::create`](../backend/src/Service/CharacterBuilderService.php) est le seul appel runtime retrouvé de `StartingEquipmentGrantService::grantForCreation`. Le reçu [`CharacterStartingEquipmentGrant`](../backend/src/Entity/CharacterStartingEquipmentGrant.php) est OneToOne vers Character ; la transaction et le verrou empêchent une seconde attribution.

Le garde « niveau total égal à 1 » n'est **pas** une preuve de création physique une fois plusieurs builds possibles. Un personnage ancien sans reçu peut avoir un nouveau build de niveau 1. Conserver l'appel exclusivement dans le builder de création du corps, et ne pas déplacer ce reçu vers Build. Les nouvelles personnalités ne doivent pas passer par `CharacterBuilderService::create`. Préserver objets, argent, grimoires physiques, babioles et snapshots d'attribution.

### R8 — Autorisation et concurrence

`levelUpAllowed` appartient au state du personnage, pas à chaque build. Le level-up le consomme aujourd'hui une seule fois. Décider s'il autorise un build sélectionné ou une progression coordonnée des cinq personnalités avant de changer ce contrat.

Au minimum, capturer/valider le build cible sous le verrou du Character, vérifier sa propriété et son statut admissible, protéger les previews et POST contre une bascule concurrente. La version de state et la version de métadonnées Build ne remplacent pas automatiquement une preuve que le même build est encore ciblé. Pas de nouveau système d'autorisation global dans ce lot.

## 5. Stratégie de migration proposée — non exécutée

### 5.1 Précontrôles et empreintes

1. Vérifier propriété et présence des trois références, état du défaut, nombre de builds et éventuels niveaux déjà migrés. Ne pas sélectionner le premier build trouvé.
2. Vérifier par propriétaire positions uniques/contiguës 1–20, classe existante, sous-classe appartenant à la classe, cohérence des gains/méthodes avec les dés. Des gains nuls historiques restent autorisés, pas complétés.
3. Contrôler les FK magiques, cohérence des propriétaires et liens de remplacement ; inventorier aussi `acquiredAtLevel`, `acquired_position`, `event_key`, `provenance`, droits legacy et références JSON à des classes/positions.
4. Capturer pour comparaison les tuples triés `(id, ancien character_id, class_id, subclass_id, position, hit_point_gain, hit_point_gain_method, acquired_at)` et les tables d'acquisitions liées. Conserver aussi ID/quantités d'inventaire, portefeuille, reçus d'équipement, tokens et state JSON. Ne pas publier de secrets ni tokens dans le rapport.

### 5.2 Expansion additive et transfert

1. Dans une transaction avec écritures concurrentes suspendues ou verrouillées dans un ordre défini : ajouter `build_id` nullable sur la table existante ; ne créer aucune copie des niveaux.
2. Remplir par `character.default_build_id` après contrôle d'appartenance. Conserver ID, ordre, dates, classes, sous-classes et gains strictement identiques.
3. Vérifier absence de null/orphelin et égalité `build.character_id = ancien character_id` ; ajouter FK/index et unicité `(build_id, position)`, puis NOT NULL.
4. Déployer l'ORM, les services, contrôleurs et requêtes adaptés ensemble. La coexistence des colonnes n'est qu'une phase de transfert, **pas deux sources de vérité durables**. Si deux versions applicatives doivent coexister, un protocole de compatibilité serait nécessaire : il n'est pas proposé implicitement ici.
5. Retirer explicitement l'ancienne FK, l'ancien index d'unicité et l'index propriétaire, puis `character_id`, après vérification des consommateurs. Ne pas utiliser `DROP ... CASCADE` ou un schema-update global.

La phase additive puis le retrait peuvent être deux étapes de la même migration atomique en maintenance ; l'exposition de builds multiples attend la validation fonctionnelle. Les FK entrantes restent sur `id` et ne sont ni recréées avec d'autres cibles ni supprimées. Les tables DBAL non mappées restent intactes.

### 5.3 ORM, droits et suppression

Déplacer l'association inverse sur Build avec ordre par position ; garder le comportement de persistance et traiter explicitement orphanRemoval. Toute insertion/retrait vérifie le build propriétaire, pas seulement Character. Ne pas cacher une écriture dans un getter. Les previews doivent retirer leur niveau temporaire du **même build**, même après exception, sans flush ni changement d'actif.

Le `getCharacter()` dérivé préserve le propriétaire physique des associations indirectes. Les validations des acquisitions doivent également comparer leur contexte au build de la ligne. Les événements sans FK de niveau restent distingués par build + position ; ne pas renuméroter l'historique.

Suppression de classe/sous-classe utilisée : refus, quel que soit le statut du build. Suppression de build avec historique : recommandation d'archivage ; tout effacement définitif exige un parcours dédié qui respecte les FK RESTRICT et les références default/active/physical. Pas de fusion automatique à la rétrogradation : proposer une migration irréversible dès que deux builds ont acquis des niveaux indépendants.

### 5.4 Invariants après transfert

- Même ensemble d'ID de niveaux et mêmes valeurs historiques ; 216 lignes si appliqué au snapshot audité sans nouvelle écriture.
- Chaque ancien niveau appartient exactement au défaut de son Character initial ; aucun niveau copié dans les autres builds.
- FK, liens de sorts et remplacements inchangés ; aucune acquisition perdue ni réattribuée par politique/classe seule.
- Unicité des positions locale au build ; deux builds peuvent chacun avoir une position 1.
- Trois références Character inchangées ; états, tokens, PV courants, dés disponibles, ressources, progressions, inventaires et reçus inchangés par la migration.
- Profil à un build identique avant/après, sous réserve de champs de contexte ajoutés explicitement.

## 6. Découpage proposé

Les lots ci-dessous sont des propositions, pas une autorisation d'élargir l'implémentation.

| Lot | Périmètre testable | Condition de sortie |
|---|---|---|
| **6B.1 — Résolution explicite et historiques** | Corriger lecture de l'historique dans le resolver et classement des choix issus d'historique ; tester scores/effets/choix pour build inactif. Aucun déplacement de niveau | Résolution d'un historique B pendant que A est actif ; aucune mutation d'A ni de ses acquisitions |
| **6B.2 — Choix de maîtrises** | Portée des acquisitions/règles et remplacement par build, sources communes préservées, migration à ID constants | Même règle, deux sélections distinctes ; régularisation sans effacement croisé |
| **6B.3 — Langues, expertises et substitutions** | Compléter formations, provenance manuelle/mixte explicitement décidée, previews et level-up | Formation initiale et multiclassage indépendants, choix communs conservés |
| **6C — Préparation physique** | Contextualiser calcul PV/effets/CON et projections de maxima de dés, préparer séparation du delta physique. Les niveaux restent communs jusqu'au transfert | Test A/P avec CON, dons et historiques distincts ; aucune réinitialisation d'état. L'adaptation Angular des maxima est nécessaire avant une vraie bascule |
| **6D — Transfert des niveaux** | Nouvelle propriété Build, migration, getters, accès explicites, SQL/administration, gains PV et dés utilisant P, garde contre deltas non référents | Conservation des données, classes/niveaux indépendants ; pas d'activation publique multi-build non sécurisée |
| **6E — Dépendances magiques minimales** | Isolation des acquisitions/choix/substitutions/grants/préparations dépendant du build, sans refaire les règles de sorts | Deux builds de même classe/politique ne partagent pas leurs acquisitions ni budgets de remplacement |
| **Lot ressources/bascule** | Politique de réserves partagées, droits/concurrence et activation ; réutilisation des moteurs et réserves existantes autant que possible | Bascule sans recharge ni perte et level-up multi-build complet |

6C et 6D doivent être revus ensemble : des niveaux encore globaux ne permettent pas de prouver seuls des dés physiques différents. Les tests à deux progressions différentes appartiennent à 6D. Pour déployer 6D avant 6E et le lot ressources, il faut **valider explicitement la restriction transitoire aux usages compatibles à un build**. Sinon, préparer ces dépendances avant l'exposition du transfert ; ne pas annoncer un level-up multi-build livré.

## 7. Plan de tests

### Isolation réutilisable

[`CharacterBuildTest::setUp`](../backend/tests/Integration/CharacterBuildTest.php) exige `CHARACTER_BUILD_ISOLATED_DATABASE`, vérifie `current_database()` et une base vide avant `SchemaTool`, puis rollback. Ce garde est à réutiliser pour les tests de migration. Les autres suites (`CharacterFeatureChoicesTest`, `BackgroundFeatureTest`, `StartingEquipmentCreationTest`, `PermanentHitPointEffectsTest`) créent des tables temporaires dans une transaction ; certaines vérifient `relpersistence = 't'`. `FeatureChoiceScopeSchema` complète les tables DBAL. Ce sont deux mécanismes existants, pas une garantie qu'APP_ENV=test choisit à lui seul une autre base.

Pour les futurs lots, utiliser Docker, une base explicitement nommée distincte de l'habituelle et une connexion dont le nom est asserté avant toute DDL/fixture. Reconstituer uniquement les tables DBAL nécessaires. Ne jamais lancer un test qui crée un schéma permanent dans la base habituelle. Le lot 6A n'en exécute aucun.

| Scénario | Assertions indispensables | Points d'appui existants |
|---|---|---|
| Migration d'un mono-build et d'un multiclassé | ID, dates, positions, classe/sous-classe, gains/méthodes et FK identiques ; null historiques préservés | `CharacterBuildTest`, fixtures de migration, `tools/test-character-lifecycle.php` |
| Deux builds de classes/niveaux différents | Niveaux totaux, positions, sous-classes et bonus de maîtrise indépendants ; un build inactif calculable sans changer l'actif | Nouveaux tests ciblés d'entités et services |
| Deux builds de même classe/sous-classe | Pas de déduplication par classe ; choix, ASI, dons et formations différents | `CharacterFeatureChoicesTest::testTwoBuildsShareDefinitionsButNotChoicesOrReplacementBudgets` à étendre |
| Multiclassage d'un build | Prérequis des seules classes de E, bonus de E, progression 1–20 et règles initial/multiclasse inchangées | `tools/test-character-lifecycle.php`, `test-character-proficiency-resolver.php`, `test-spell-slot-calculation.php` |
| Level-up d'E inactif | Seuls ses niveaux/ASI/dons/choix évoluent ; aucun delta physique si E != P ; rollback complet sur choix invalide | `CharacterFeatureChoicesTest`, `PermanentAbilityAdjustmentsTest` |
| PV physiques et capacités | P et A de CON/dons/ASI/classes/niveaux différents ; gains + effet fixe/par niveau/par classe issus de P ; objets/race/ajustements communs comptés une fois | `PermanentHitPointEffectsTest`, `PermanentAbilityAdjustmentsTest` |
| Bascule A→B→A avec consommations | Même maximum PV, PV courants/temp., maxima et dés restants ; aucune mutation ressources, slots, progressions, inventaire | Tests state + mapper Angular, pas seulement test du calculateur |
| Repos et PATCH de dés | Types/maxima/récupération de P, refus d'un pool de A absent de P, pas de réinitialisation de progression | `tools/test-character-lifecycle.php`, tests portail/state |
| Historique PV incomplet | Maximum null, pas de gain inventé ; correction cible le build explicite ; non-référent ne bloque pas abusivement les PV physiques | `PermanentHitPointEffectsTest`, contrôleur d'historique |
| Aptitudes d'historiques | A et B ont des historiques différents ; resolver explicite, effets et visibilité corrects ; éventuels choix scindés | `BackgroundFeatureTest`, `ImportBackgroundFeaturesCommandTest` |
| Équipement initial | Création physique une fois ; ajout build, multiclassage, level-up et bascule sans nouvel objet, argent, reçu, grimoire ou babiole, y compris personnage ancien sans reçu | `StartingEquipmentCreationTest`, `tools/test-character-builder-transaction.php` |
| Magie de même politique | Acquisitions, quotas et préparations séparés ; `classLevelId` étranger au build refusé ; synchro B ne retire pas les sorts A | `CharacterAcquisitionTest`, `SpellSelectionPresentationTest`, outils level-up/substitutions |
| Réserves partagées | Capacité théorique par build distincte des valeurs communes ; changement de maximum sans recharge/perte selon décision validée | `tools/test-spell-slot-synchronization.php`, `MagicItemResourceLifecycleTest` |
| Suppression / catalogue | Classe et sous-classe utilisées uniquement par build inactif restent protégées ; garde d'usage compte la personne une fois ; droits legacy acquis sur le bon build | outils `test-custom-reference-feature-rules.php`, `test-custom-reference-resource-rules.php`, `CharacterFeatureChoicesTest` |
| FK et suppression de build | Build référencé non supprimable sans décision ; FK sort RESTRICT conservées ; build étranger rejeté, aucune chaîne de remplacement inter-build | Nouveaux tests d'intégrité sur base isolée |
| Concurrence et previews | Preview sans écriture ; échec nettoie le niveau transitoire ; double POST, bascule concurrente et build périmé refusés | `tools/test-player-concurrency.php`, tests de fingerprints de choix |
| Non-régression mono-build | Profils MJ/joueur, formations, ressources, spells, builder et level-up identiques ; états et droits historiques conservés | Suites ciblées existantes citées ci-dessus, pas la totalité du dépôt |

Les suites existantes de builds/choix ne démontrent pas des classes indépendantes : leur constructeur de niveaux reçoit toujours Character. Les fixtures et tests qui vident ou modifient directement `getClassLevels()` doivent cibler un build explicite et conserver les cas à un build par défaut.

## 8. Arbitrages requis

1. **Ordre des lots :** valider les préparations formations/physique avant transfert fonctionnel, ou autoriser une migration technique à exposition limitée en attendant magie/ressources.
2. **Autorisation de level-up :** une autorisation consommée par build, ou progression coordonnée ? Ne pas déduire ce choix du booléen actuel.
3. **Réserves magiques partagées :** quel build/règle détermine maxima, accès et recharges ? Que faire si les niveaux diffèrent ? Le maximum physique des PV n'est pas une réponse pour les slots.
4. **Sources ambiguës :** portée des formations manuelles, substitutions mêlant sources communes et propres, choix de capacités accordés par plusieurs sources ; aucune affectation arbitraire.
5. **Effets persistants :** imprégnations, invocations et effets créés avant bascule ; provenance de build, puissance figée ou dynamique et conditions de fin.
6. **Édition/suppression :** modifier ou remplacer P et supprimer un build ne sont pas de simples changements d'actif. Décider la politique d'archivage et les conséquences sur les PV/dés sans régénérer les consommations.
7. **Statuts et concurrence :** qui peut faire progresser un build draft/inactif, quel contexte attendu doit accompagner le POST, et à quel moment un build devient activable ?

Les décisions déjà acquises ne sont pas rouvertes : inventaire/argent/race/campagne communs ; classes et constructions indépendantes ; PV et dés depuis P ; aucune nouvelle attribution d'équipement hors création physique ; pas de nouvelle réserve/historique physique parallèle.

## 9. Recommandation du prochain lot

**Implémenter 6B.1 : compléter la résolution explicite des aptitudes d'historiques et leur portée de choix, sans déplacer `CharacterClassLevel`.**

Périmètre proposé : `CharacterFeatureResolver::isRuleApplicable` pour l'historique explicitement demandé, `FeatureChoiceReader::isBuildScoped` pour cette provenance, et tests de deux builds d'historiques différents incluant un calcul de caractéristique effective du build inactif. Si des acquisitions historiques de choix existent, contrôler leur provenance et prévoir un transfert ciblé, jamais modifier la migration exécutée. Ne pas ajouter de flux UI ni de synchro magique prématurée.

Ce correctif traite un écart concret introduit par l'évolution des historiques et fiabilise le contexte requis par les PV de référence. **Le prochain chantier structurel est ensuite 6B.2/6B.3, la portée des formations.** Le transfert des classes n'est pas recommandé comme prochain patch isolé : ses dépendances et la frontière de déploiement doivent être validées avant exécution.

## Annexe — Méthode de recherche et limites

Recherches systématiques sur `backend/src`, `backend/migrations`, `backend/tests`, `backend/tools` et `frontend/src` : `CharacterClassLevel`, `character_class_level`, `classLevels`, `class_level_id`, `opportunity_level_id`, `getClassLevels`, `getTotalLevel`, `getLevelInClass`, `getSubclassFor`, `getProficiencyBonus`, `getNextLevelPosition`, et usages de `physicalReferenceBuild`. Inspection des chemins métier centraux et des dépendances indirectes ci-dessus, des mappings et du schéma SQL réel. Pas de recherche sur des dumps de secrets, pas d'appel applicatif de mutation.

Les commandes Symfony qui initialisent/importent les règles réutilisent les services de catalogue ; ne pas confondre `CharacterClassLevelRule` (référence de progression) et `CharacterClassLevel` (niveau acquis). Les commandes ne révèlent pas de création directe de niveaux via les motifs recherchés ; les imports de choix passent notamment par `Catalogue/FeatureChoiceCatalogue`, qui contient du SQL à adapter. Les migrations historiques contenant les anciens noms restent des historiques à tester, pas à réécrire.

La cartographie décrit les adaptations nécessaires ; elle ne certifie pas par exécution une future bascule, un level-up multi-build, le comportement navigateur ni un déploiement. Aucun benchmark, aucune migration pending vérifiée par exécution, aucun test de production. Les références aux méthodes sont la preuve statique ; les tableaux de comptage sont les seules observations de données locales de ce lot.
