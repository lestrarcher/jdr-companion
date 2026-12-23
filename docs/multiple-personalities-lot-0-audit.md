# Personnalités multiples — Lot 0 : audit d’architecture

Date : 22 décembre 2026. Statut : **proposition à valider, aucune implémentation**.

## 1. Périmètre et conclusion

Audit du dépôt local `D:\Dev\jdr-companion`, branche `fix/display-photo-title`, commit `f98bd1651e502bdf77759af9bee6fc066931d72b`. L’état Git initial contient uniquement un fichier non suivi préexistant, `audit_sorts.csv`. Il est préservé. Le seul ajout de cet audit est ce rapport.

**La fonctionnalité est faisable, mais traverse le modèle de personnage : ce n’est pas un simple sélecteur d’interface.** Je recommande l’approche A, introduite progressivement : conserver le `Character` historique comme identité physique et de campagne, lui rattacher des builds explicites, et adapter les moteurs existants à un contexte corps/build/session. Il faut réutiliser leurs règles et workflows, pas conserver à tout prix leurs signatures actuelles.

L’approche B économise une partie des migrations de choix de construction, mais déplace la complexité vers presque toutes les opérations de jeu. Un même argument `Character` désigne aujourd’hui à la fois le titulaire des sorts et le propriétaire des objets, des effets et des invocations. Passer simplement le Character de la personnalité active casserait cette unité. Dupliquer les états puis les recopier à chaque bascule serait particulièrement risqué.

Les difficultés principales sont :

- Séparer les données de build sans perdre les acquisitions et leurs provenances, y compris les tables gérées directement en DBAL.
- Partager certaines réserves sans recharge à la bascule et sans collision entre deux builds identiques.
- Réutiliser le level up tout en appliquant une seule progression physique des PV/dés de vie.
- Rendre toutes les commandes et réponses sensibles à la personnalité et à sa révision, même quand le token et le Character restent identiques.
- Conserver les occurrences de concentration, effets, objets et créatures ; distinguer leur origine de leur propriétaire physique.

### Nature des preuves

**Constat** signifie vérifié dans les fichiers de ce commit. **Proposition** désigne un contrat futur. **Décision MJ** désigne un choix fonctionnel non arrêté. Les liens donnent un fichier et une ligne de départ (`#L…`) ; les symboles précisent le passage pertinent.

Audit statique uniquement : aucun accès à la production, aucune requête de données, aucune migration, aucun import, aucun changement de personnage. Aucun test applicatif ni benchmark exécuté : certains tests écrivent leurs fixtures et ce lot interdit les modifications de données. La disponibilité réelle des références, des cinq fiches, du build de Frank et des règles d’invocation en base n’est donc pas certifiée. Les valeurs 13/109 et les fiches du besoin sont des entrées fonctionnelles, pas des observations de production.

### Cas de référence fourni

Toutes les personnalités sont annoncées Ressuscité, niveau 13, avec un maximum physique commun de 109 PV et une progression Venlee commune.

| Personnalité | Construction souhaitée | Historique | FOR / DEX / CON / INT / SAG / CHA fournis |
|---|---|---|---|
| Frank Enstein (OG) | Ensorceleur — Lignée draconique | Hanté | 9 / 14 / 16 / 11 / 10 / 20 |
| Frank Ribery | Ensorceleur — Lignée draconique | Héros du peuple | 9 / 14 / 16 / 11 / 10 / 20 |
| Frank Herbert | Occultiste — Génie (Dao) | Archéologue | 9 / 14 / 16 / 11 / 10 / 20 |
| Frank Lin | Clerc — Domaine de la Tombe | Acolyte | 9 / 14 / 16 / 10 / 20 / 11 |
| Frank Carter | Roublard — Fantôme | Criminel | 9 / 16 / 16 / 11 / 13 / 10 |

La construction OG actuellement en production est décrite dans le besoin comme Occultiste 2 / Ensorceleur 11. Ce rapport ne vérifie ni ne modifie cette donnée. Enstein/Ribery constituent un test essentiel : une clé de classe ou de sous-classe ne peut pas identifier une personnalité.

## 2. Architecture actuelle et écarts avec le contexte historique

### 2.1 Identité et accès

- [`Character`](../backend/src/Entity/Character.php#L12) possède un identifiant, une campagne, un slug unique dans la campagne, un nom, `playerName`, race, historique, `definition` JSON et des collections de construction et de possessions. Il n’existe pas ici de relation directe « compte joueur propriétaire du personnage » : `playerName` est un libellé.
- [`Campaign::owner`](../backend/src/Entity/Campaign.php#L30) référence le `User` du MJ. [`CampaignVoter::voteOnAttribute`](../backend/src/Security/Voter/CampaignVoter.php#L37) compare ce propriétaire à l’utilisateur authentifié.
- [`CharacterSessionState`](../backend/src/Entity/CharacterSessionState.php#L11) est unique par `(game_session_id, character_id)`. Il porte le token public, `participating`, `levelUpAllowed`, un JSON mutable et une révision Doctrine optimiste.
- [`PlayerCharacterAccess::requireParticipating / lockForMutation`](../backend/src/Service/PlayerCharacterAccess.php#L21) résout le token vers cet état, puis verrouille et recharge Character, session et état pour les mutations ; la session doit être ouverte.
- [`CharacterProfileController::show`](../backend/src/Controller/CharacterProfileController.php#L28) résout un Character dans une campagne et produit un profil **sans session**. Il ne faut pas lui attribuer arbitrairement une session pour afficher un build.

Conséquence : conserver l’identité et le token existants satisfait le besoin de ne pas multiplier les accès joueurs. Créer un modèle de comptes joueurs serait un chantier distinct, non nécessaire ici.

### 2.2 Les données ne sont pas toutes « dans le state »

```text
User (MJ) → Campaign → Character
                          ├── construction : niveaux, scores, dons, choix, sorts…
                          ├── corps : inventaire, portefeuille, race, progressions attribuées
                          ├── concentration et inspiration globales au personnage
                          ├── effets actifs source/cible et groupes de créatures
                          └── CharacterSessionState (une ligne par session)
                                ├── token, participation, autorisation level up, révision
                                └── PV, dés de vie, ressources, progressions courantes,
                                    préparations, forme sauvage, reçus de lancement…
```

Le profil assemble ces sources via [`CharacterSessionStateSerializer::serializeProjection`](../backend/src/Service/CharacterSessionStateSerializer.php#L42), puis [`CharacterProfileSerializer::serializeInContext`](../backend/src/Service/CharacterProfileSerializer.php#L115). Les objets influencent également les scores, la CA, les attaques et les jets : la frontière corps/build traverse les calculateurs.

### 2.3 Points déjà livrés à ne pas reconstruire

- [`CharacterFeatureResolver::resolve`](../backend/src/Service/CharacterFeatureResolver.php#L33) accepte déjà `progressionValues`. Les progressions réversibles utilisent le contexte explicite ; les irréversibles utilisent `CharacterProgression.maximumReached` dans `isRuleApplicable`, ligne 158. La description « prochaine étape = activation runtime » du document historique n’est plus l’état du code.
- [`PlayerCharacterStateUpdater::merge`](../backend/src/Service/PlayerCharacterStateUpdater.php#L21) valide une liste de champs, les bornes et plusieurs droits de mutation. [`updatePublic`](../backend/src/Controller/CharacterSessionStateController.php#L682) exige une révision et refait le contrôle sous verrou. Le PATCH global n’est plus un remplacement libre de JSON.
- [`CharacterFeatureReadContext`](../backend/src/Dto/CharacterFeatureReadContext.php#L12) mutualise les règles pendant une projection synchrone et se ferme ensuite. Ce n’est pas un cache persistant ; il compare aussi l’objet Character et les valeurs de progression.
- Le dashboard a une projection légère et groupe la lecture des créatures ; le portail possède déjà des protections contre les réponses périmées.

## 3. Cartographie backend et matrice des impacts A/B

Dans les tableaux : **C** = corps/identité, **B** = build, **S** = contexte explicite de session. Pour A, « qualifier par build » inclut les écritures, contraintes et recherches, pas seulement la sérialisation. Pour B, « router » implique un propriétaire canonique vérifié côté serveur, sans copier les données communes.

| Domaine | Stockage, calcul et référence actuels vérifiés | Cible | Adaptation A | Adaptation B |
|---|---|---|---|---|
| Création et édition | [`CharacterController::list/create`](../backend/src/Controller/CharacterController.php#L29), [`CharacterBuilderService::create`](../backend/src/Service/CharacterBuilderService.php#L37), `CharacterBuilderController`. Le builder crée un Character puis appelle le moteur de level up pour le premier niveau ; les modifications sont réparties entre contrôleurs spécialisés. Référence : Character ID. | C+B | Créer corps + build initial dans la même transaction ; édition explicitement ciblée. | Créer un membre technique, sans l’exposer dans le roster, sans nouveau state/token physique. |
| Campagne, accès, références | `Character.campaign`, `Campaign.owner`, token de `CharacterSessionState`, [`CampaignFigure.character`](../backend/src/Entity/CampaignFigure.php#L38). `CharacterRepository` n’ajoute aucun filtrage métier. | C | Garder les FK historiques et les voters ; vérifier l’appartenance de chaque build au corps. | Toutes les listes/recherches et routes ID doivent distinguer membre et racine ; filtrer l’UI seul ne suffit pas. |
| Profil courant | [`CharacterProfileSerializer::serialize`](../backend/src/Service/CharacterProfileSerializer.php#L41), `serializeForDashboard` ligne 52 ; `CharacterSessionStateSerializer` ajoute sorts, effets, concentration et état. | C+B+S | Contextualiser la projection ; conserver `character.id` physique. | Composer deux Character, jamais sérialiser le membre seul comme profil public. |
| Scores, ASI, modificateurs | `CharacterAbilityScore`, `CharacterAbilityAdjustment`, choix raciaux, dons ; [`CharacterAbilityCalculator::calculate/calculatePermanentValue`](../backend/src/Service/CharacterAbilityCalculator.php#L48) lit aussi les objets du Character. `CharacterAbilityAdjustmentController` et `CharacterRollModifierCollector`. | B+C | Scores/ASI de build ; race/objets communs ; portée explicite des ajustements narratifs. | Scores du membre, effets d’objets et race du corps ; pas de copie des possessions pour satisfaire le calculateur. |
| Classes, sous-classes, niveaux | [`CharacterClassLevel`](../backend/src/Entity/CharacterClassLevel.php#L10), position unique par Character ; méthodes `Character::getTotalLevel/getLevelInClass/getSubclassFor`. | B | Unicité `(build_id, position)`, associations et getters de construction contextualisés. | Collections déjà séparées ; contrôler le niveau cible commun hors de chaque Character. |
| Historique, compétences, langues, expertises, sauvegardes | `Character.background`, `CharacterProficiencyChoice`, `CharacterLanguageChoice`, `CharacterExpertiseChoice`, substitutions et `CharacterManualGrant` ; [`CharacterTrainingResolver::resolve`](../backend/src/Service/CharacterTrainingResolver.php#L75), [`CharacterProficiencyResolver::resolve`](../backend/src/Service/CharacterProficiencyResolver.php#L30), [`CharacterTrainingPresenter::resolved`](../backend/src/Service/CharacterTrainingPresenter.php#L13). Règles de catalogue + sélections par Character. | B+C | Qualifier les choix et l’historique ; réutiliser les règles raciales communes sans dupliquer les sélections communes. | Réutilisation des choix du membre ; brancher les sources raciales et corporelles communes. |
| Dons et capacités | `CharacterFeat`, `CharacterFeatureAssignment`, `CharacterFeatureRule`, `CharacterFeatureResolver`; `CharacterFeatureChoices`/`FeatureChoiceReader` lisent aussi DBAL. Référence Character, positions de niveau, clés de choix. | B+C+S | Choix de build, attributions corporelles explicitement distinctes ; mêmes règles d’éligibilité. | Choix sur membre, mais unions contrôlées des capacités raciales/progressions du corps. |
| Métamagies, manifestations, pactes | [`CharacterFeatureChoices::applyLevel`](../backend/src/Service/CharacterFeatureChoices.php#L107), [`FeatureChoiceReader::history/evaluate`](../backend/src/Service/FeatureChoiceReader.php#L42), `character_feature_choice` et règles de groupes. `CharacterSpellMetamagic` consomme les points. | B, coûts C/B | Qualifier historique et fenêtres de remplacement ; conserver les clés/provenances. | Réutiliser les choix distincts ; router les coûts et les objets de pacte. |
| Sorts et incantation | [`CharacterSpellAcquisition`](../backend/src/Entity/CharacterSpellAcquisition.php#L9), choix/révisions/substitutions/qualifications, `CharacterFeatureSpellService`, `CharacterSpellAccessResolver`, [`PlayerSpellDirectory::forCharacter`](../backend/src/Service/PlayerSpellDirectory.php#L35). Acquisitions par Character et niveau de classe. [`CharacterSpellPreparation`](../backend/src/Service/CharacterSpellPreparation.php#L17) range les préparations dans le state par policy ID. | B+C+S | Qualifier acquisitions et préparations par build ; statistiques du build, sorts d’objets du corps. | Acquisitions séparées existantes ; isoler les préparations du state commun et router les objets. |
| Lancement de sorts | [`CharacterSpellCastExecutor::execute`](../backend/src/Service/CharacterSpellCastExecutor.php#L33), validator, eligibility, availability, métamagie et [`SpellCastReceipts`](../backend/src/Service/SpellCastReceipts.php#L24). Le même Character sert aux droits, coûts, objets et cibles. | B+C+S | Résoudre le contexte une fois sous verrou ; reçus avec provenance build et ancienne compatibilité. | Adaptation indispensable de l’exécuteur malgré réutilisation des acquisitions ; séparation lanceur-build/propriétaire-corps. |
| Ressources, slots | [`CharacterResourceResolver::resolve`](../backend/src/Service/CharacterResourceResolver.php#L32), `TrackableResourceDefinition/Rule`, `CharacterSpellSlotCalculator`, [`CharacterSpellSlotStateService::effectiveMaximums`](../backend/src/Service/CharacterSpellSlotStateService.php#L22). State par slug (`spell-slot-N`, `warlock-pact-slots`, etc.). | B+C+S | Couche d’association à des réserves canoniques ; règles/calculs conservés. | Même besoin : plusieurs membres avec le même slug ne définissent pas une politique de partage. |
| PV, dés de vie | [`CharacterHitPointCalculator::calculate`](../backend/src/Service/CharacterHitPointCalculator.php#L24) : gains bruts des niveaux + CON + effets passifs ; maximum nullable si historique incomplet. `CharacterHitPointStateService` applique les ajustements/épuisement ; state PV et dés par `dN`. | C, contributions B à décider | Séparer le calcul physique autoritaire du détail des gains de build ; registre de gains communs. | Ne pas prendre automatiquement les PV du membre actif ni synchroniser cinq maxima concurrents. |
| Inventaire, équipement, argent | `CharacterMagicItem`, `CharacterWallet`, usages de sorts d’objets ; [`CharacterInventory::acquire`](../backend/src/Service/CharacterInventory.php#L45), [`CharacterEquipmentService::equip`](../backend/src/Service/CharacterEquipmentService.php#L13). Propriétaire Character ; calculs CA/armes consultent ses objets et ses scores. | C+B | Garder possessions et portefeuille ; paramètres explicites de build pour éligibilité/statistiques. | Router tous les contrôles d’appartenance vers la racine ; adapter aussi les calculateurs. |
| Grimoires, pacte, infusions | `SpellbookEntry` lié à un exemplaire ; [`SpellbookLibrary::accessibleSpellIds`](../backend/src/Service/SpellbookLibrary.php#L34), [`PactTomeBinding::view`](../backend/src/Service/PactTomeBinding.php#L14), `CharacterItemInfusion.creator/item/choiceKey`. | C+B | Objet physique unique ; droit/choix et origine de création de build. | Le membre peut porter le droit mais pas une seconde possession ; le routage traverse DBAL également. |
| Effets temporaires | [`CharacterActiveEffect`](../backend/src/Entity/CharacterActiveEffect.php#L12) source/cible Character, version, snapshot du grant, session d’origine. `CharacterActiveEffectSerializer`, `TemporaryEffectResolver`, [`CharacterActiveEffectService::removeOnEvent`](../backend/src/Service/CharacterActiveEffectService.php#L89). | C+B+S | Garder occurrences/cibles ; ajouter origine build et politique de changement de personnalité. | Rattacher cible/source physiques à la racine, garder séparément l’origine build. |
| Progressions | [`CharacterProgression`](../backend/src/Entity/CharacterProgression.php#L11) : attribution, notes, maximum atteint ; valeur courante dans state par slug. [`CharacterSessionStateSynchronizer::synchronize`](../backend/src/Service/CharacterSessionStateSynchronizer.php#L32), `CharacterProgressionMaximumRecorder`. | C+S, accès B | Une attribution corporelle ; transmettre les mêmes valeurs à chaque résolution de build. | Ne pas dupliquer attribution/maximum atteint sur les membres. Adapter le resolver qui lit actuellement `getProgressions()`. |
| Repos | [`CharacterRestService::apply`](../backend/src/Service/CharacterRestService.php#L33), `RestRequest` rattaché au state. Recharge, slots, dés, effets, concentration, objets, infusions et choix post-repos. | C+B+S | Un repos du corps, chaque pool une fois, chaque build concerné pour ses choix. | Même orchestration obligatoire ; appeler `apply` sur cinq Character serait incorrect. |
| Choix post-repos | [`CharacterPostRestChoiceState`](../backend/src/Entity/CharacterPostRestChoiceState.php#L12) unique par Character ; [`CharacterPostRestChoices::afterLongRest/confirm`](../backend/src/Service/CharacterPostRestChoices.php#L29). | B avec sources communes | Partition par build/source, tokens de confirmation contextualisés. | Réutiliser états distincts des membres ; repos de la racine doit les rouvrir explicitement. |
| Level up | [`CharacterLevelUpService::levelUp`](../backend/src/Service/CharacterLevelUpService.php#L40), options/request resolver/multiclass eligibility, `CharacterLevelUpSpells`. Transaction et consommation du booléen d’autorisation. | B+C+S | Moteur existant contextualisé + autorisation par objectif/build + gain corporel unique. | Moteur actuel refuse une autorisation d’un autre Character : adaptation nécessaire même avec des membres. |
| Combat et initiative | `GameSession.displayState`, [`InitiativeParticipant`](../frontend/src/app/core/models/live-session-state.model.ts#L45), [`InitiativeControl`](../frontend/src/app/features/control-dashboard/components/initiative-control/initiative-control.ts#L144). ID `character-${characterId}`, nom/portrait copiés. Actions disponibles : [`CharacterActionResolver::resolve`](../backend/src/Service/CharacterActionResolver.php#L21). | C, catalogue B | Garder combattant, rang, initiative ; actualiser seulement sa présentation si voulu. | N’ajouter que la racine ; ne jamais remplacer son ID par celui du membre. |
| Concentration | `Character.concentration` JSON ; [`CharacterConcentration::start/endCharacter`](../backend/src/Service/CharacterConcentration.php#L19), IDs exacts d’effets et groupes liés. | C avec origine B | Une seule concentration ; politique explicite conserver/terminer à la bascule. | Toujours stocker sur racine ; sinon deux membres pourraient concentrer simultanément. |
| Créatures contrôlées | `ControlledCreatureGroup.character`, `ControlledCreature`, snapshots, `castId`, `concentrationId`, révision propre ; [`ControlledCreatureService::listForPlayer`](../backend/src/Service/ControlledCreatureService.php#L34), [`SpellInvocationCasting::prepare`](../backend/src/Service/SpellInvocationCasting.php#L32). | C, origine B | Conserver propriétaire et occurrences ; tracer build source sans recalcul rétroactif des snapshots. | Router propriétaire et contrôles d’accès vers racine ; conserver les droits de contrôle par créature. |
| Forme sauvage | [`WildShapeSessionService`](../backend/src/Service/WildShapeSessionService.php#L9) : `state.wildShape`, profil druide tiré des classes, usages séparés, PV de forme indépendants des PV normaux. | C+B+S | Garder couche de transformation distincte du build ; règle de coexistence à valider. | Pas un modèle réutilisable tel quel pour les personnalités ; même adaptation de contexte. |
| Dashboard, fraîcheur | [`CharacterSessionStateController::dashboard`](../backend/src/Controller/CharacterSessionStateController.php#L77), sérialiseurs légers, résumés groupés de créatures ; révisions state et groupes, pas une révision globale de toutes les définitions. | C+B+S | Projection active seule et métadonnées des autres builds. | Filtrage SQL des membres, jointure active ; ne pas hydrater cinq profils puis filtrer. |

### 3.1 Contraintes et SQL directs à ne pas oublier

La migration ne peut pas se limiter aux collections visibles dans `Character.php`.

| Zone | Preuve et conséquence |
|---|---|
| Niveaux | `CharacterClassLevel`, lignes 12–15 : unicité Character + position ; cinq niveaux 13 exigent une portée build. Conserver les IDs des niveaux, référencés par les acquisitions. |
| Choix de capacités | [`Version20261108020000`](../backend/migrations/Version20261108020000.php#L23), `FeatureChoiceReader` lignes 19–20, 46, 186 : `character_feature_choice`, `feature_choice_legacy_rule`, fenêtres de remplacement et prérequis recherchent le Character. Ajouter le build aux lectures, écritures, index et unicités ; ne pas changer les catalogues `feature_choice_*` globaux. |
| Sorts de capacités | [`Version20261023001000`](../backend/migrations/Version20261023001000.php#L10), [`Version20261104020000`](../backend/migrations/Version20261104020000.php#L9) : `character_feature_spell`, `character_spell_grant_ability_choice`. Ce dernier a une PK `(character_id, grant_id)` incompatible avec plusieurs choix indépendants pour le même grant. |
| Choix post-repos | [`Version20261215210000`](../backend/migrations/Version20261215210000.php#L22) : PK `character_id`. La sélection d’une personnalité ne doit pas écraser celle d’une autre. |
| Acquisition de sorts | `CharacterSpellAcquisition::validate`, ligne 62, lie Character, niveau et politique ; le remplacement doit rester dans le même build. Les anciennes acquisitions/retraits/révisions ne doivent pas être réaffectés à un nouveau build par simple substitution de classe. |
| Préparations JSON | `CharacterSpellPreparation`, lignes 33, 59, 99 : clés policy et un booléen `spellPreparationAllowed`. Deux ensorceleurs utilisant une même politique démontrent que la politique/classe n’est pas une identité de build ; le verrou de préparation doit également avoir une portée. |
| Objets liés à une capacité | `PactTomeBinding` ligne 17 utilise `pact_owner_id`, et les infusions référencent une clé de choix. Préserver la possession physique et distinguer le bénéficiaire du droit magique. |

Les catalogues de classes, races, capacités, sorts, règles et historiques restent partagés. Ce sont les **acquisitions, sélections et droits individuels**, et non les définitions de référence, qui deviennent propres au build.

### 3.2 Hypothèses implicites « un Character = un build »

1. Tous les getters de construction et calculateurs prennent un Character unique.
2. Les recherches d’acquisitions et de choix utilisent son ID sans autre dimension.
3. Le même objet fournit équipement et caractéristiques au calculateur de scores.
4. Les ressources d’un state sont identifiées par slug ; aucune association explicite de partage.
5. Le level up exige `authorization->getCharacter() === $character`, puis retire l’autorisation après une montée.
6. `snapshotForLevelUp` cherche **tous** les states de ce Character ; les gains sont appliqués à chacun.
7. Le profil de campagne sans session suppose un seul build à afficher.
8. Les réponses/modales reconnaissent souvent un personnage par token ou ID ; ils resteront identiques à la bascule.

### 3.3 Limites fonctionnelles observées

Le modèle joueur [`character.model.ts`](../frontend/src/app/core/models/character.model.ts#L97), la factory de state et l’updater ne définissent pas de compteurs structurés de sauvegardes contre la mort ni de liste générale de conditions. Les effets temporaires et l’épuisement existent ; cela ne démontre pas un moteur universel de conditions. Les recherches ciblées dans `backend/src` et `frontend/src/app` n’ont pas identifié de compteur persistant d’action/action bonus/réaction/déplacement consommé. `PlayerTurn` présente les actions, sorts et ressources et déclenche certaines consommations, sans constituer un arbitre complet du tour.

Ces éléments du besoin doivent donc être classés « communs si/quand modélisés » ; leur création ne doit pas être cachée dans le lot de personnalités. Aucune affirmation d’absence dans une base de production inconnue n’est faite ici.

### 3.4 Portes d’entrée HTTP à porter avec les services

Le portage des services doit être accompagné de leurs contrôleurs, faute de quoi une route secondaire pourrait continuer à écrire dans le build par défaut.

| Entrée | Fichiers et symboles |
|---|---|
| Construction, profil et niveau | `CharacterController::create/list`, `CharacterBuilderController`, `CharacterProfileController::show`, `CharacterLevelUpController::options/levelUp`, `CharacterSessionStateController::publicLevelUpOptions/publicLevelUp`. |
| Formations et choix | [`CharacterTrainingController::choices/grant`](../backend/src/Controller/CharacterTrainingController.php#L38), [`CharacterFeatureChoicesController::show/save/player/preview/playerPreview`](../backend/src/Controller/CharacterFeatureChoicesController.php#L20), `CharacterFeatureAssignmentController`, `CharacterFeatureSpellController`, `CharacterAbilityAdjustmentController`. |
| Sorts | [`CharacterSpellAcquisitionController`](../backend/src/Controller/CharacterSpellAcquisitionController.php#L13) : initialisation, historique, qualification et révision ; `CharacterSpellSubstitutionController`, `CharacterSpellbookController` ; [`PlayerSpellController::cast/update`](../backend/src/Controller/PlayerSpellController.php#L44). |
| État et repos | `CharacterSessionStateController::updatePublic/updateProgression/updateLevelUpPermission`, [`RestRequestController::resolve`](../backend/src/Controller/RestRequestController.php#L230), [`PlayerPostRestChoicesController::confirm`](../backend/src/Controller/PlayerPostRestChoicesController.php#L32), `CharacterActionController`. |
| Corps et équipement | `CharacterHitPointController`, `CharacterWalletController`, `CharacterMagicItemController`, [`PublicCharacterMagicItemController::list/acquire/update`](../backend/src/Controller/PublicCharacterMagicItemController.php#L41), `CharacterInspirationController` : identité corporelle inchangée, contexte de build pour les droits dérivés. |
| Effets et concentration | `PublicCharacterTemporaryEffectActivationController`, `PublicCharacterActiveEffectController`, [`CharacterConcentrationController::player/gm`](../backend/src/Controller/CharacterConcentrationController.php#L21). |
| Créatures et formes | [`PublicControlledCreatureController`](../backend/src/Controller/PublicControlledCreatureController.php#L14), [`ControlledCreatureAdminController`](../backend/src/Controller/ControlledCreatureAdminController.php#L17), [`SpellInvocationController::player/gm/gmCast`](../backend/src/Controller/SpellInvocationController.php#L31), [`PublicWildShapeController::get/features/mutate`](../backend/src/Controller/PublicWildShapeController.php#L18). |

Les repositories de catalogue (capacités, ressources, sorts) conservent leurs contrôles de visibilité par propriétaire de campagne. `CharacterRepository` et `CharacterSessionStateRepository` restent les entrées de résolution d’identité ; les repositories d’effets et groupes de créatures restent rattachés au corps. Les requêtes d’acquisitions/choix, parfois en SQL direct plutôt qu’en repository dédié, reçoivent la portée build.

## 4. Comparaison des architectures

| Critère | A — Character physique + CharacterBuild | B — Character membres + identité commune |
|---|---|---|
| Réutilisation des règles | Forte : mêmes algorithmes et catalogues, adaptation de leurs entrées et accès aux choix. | Forte pour construction pure ; nettement moindre pour services mélangeant corps et build. |
| Travail initial | Élevé : relations Doctrine, DBAL, contextes, contraintes, migration des choix existants. | Moyen pour stocker cinq constructions ; élevé pour rendre le jeu sûr et cohérent. |
| Conservation de l’ID historique | Naturelle : aucune référence corporelle à déplacer. | Possible seulement avec une racine canonique conservant l’ID de Frank ; les autres IDs restent internes. |
| Inventaire, effets, concentration, créatures | Restent sur leur propriétaire existant. | Tous les accès doivent router vers la racine ; danger de vérifier l’appartenance contre le membre. |
| Roster et endpoints directs | Un Character reste une entrée ; pas de filtre de membres à oublier. | Filtrer listes, ajout aux sessions, figures, cibles de sorts, administration, export et routes directes. Les états `participating=false` sont toujours listés au MJ, donc ce drapeau ne masque pas un build. |
| Données raciales/progressions communes | Une source de vérité, composition explicite. | Copies interdites ; adaptation des getters/resolvers ou surcharges de contexte. |
| Level up | Même moteur, choix de build et application physique séparés. | Même séparation nécessaire ; autorisation actuelle incompatible avec une racine différente. |
| Risque pour personnages ordinaires | Important au début car chemins communs modifiés ; maîtrisable par migration vers un build par défaut et tests d’équivalence. | Faible pour une lecture ordinaire non touchée, mais routage transversal durable pour toutes les mutations. |
| Coût de maintenance | Plus explicite après migration. | Deux sens permanents du mot Character, exceptions et risques de fuites de membres. |
| Réversibilité | Additive jusqu’à activation ; après des choix divergents, retour de code limité sans perdre l’accès aux builds. | Groupement désactivable, mais retrait du routage après jeu divergent ne restaure pas automatiquement des données cohérentes. |

**Recommandation : A progressive.** Le critère décisif est le nombre de contrats déjà fondés sur l’unicité du corps : tokens, objets, effets source/cible, concentration, créatures, figures et initiative. Il est préférable de préserver leur signification et d’expliciter le build dans les moteurs que de conserver des signatures qui deviendraient ambiguës.

B reste une alternative défendable si une étude de portage démontre un coût de migration A disproportionné. Son prototype devra prouver un lancement depuis un membre avec objet, effet sur une cible, concentration et invocation détenus par la racine. Une démonstration limitée à l’affichage ou au level up n’est pas suffisante.

### Variante C examinée : snapshots de build chargés dans Character

Sauvegarder chaque construction en JSON puis remplacer les collections du Character à chaque bascule conserverait les signatures. Cette variante est déconseillée : `orphanRemoval`, FK des acquisitions vers les niveaux, IDs de choix de capacités, objets de pacte et historique de révisions rendent le remplacement destructeur ou très délicat. Un clone de Character avec un ID emprunté ne constitue pas non plus un contexte fiable pour Doctrine et les lectures DBAL.

Une façade de lecture explicite corps/build est utile pour A ou B ; elle n’est pas une troisième persistance et ne doit pas simuler une entité Doctrine mutable.

## 5. Modèle cible proposé et répartition des données

Les noms ci-dessous sont conceptuels ; aucune entité n’est créée dans ce lot.

```text
Character (ID historique, campagne, joueur affiché, race, objets, portefeuille,
           progressions attribuées, inspiration, concentration)
  ├── CharacterBuild [1..n]
  │     id, characterId, name, portrait, background, status, revision
  │     scores, niveaux, ASI/dons, formations, acquisitions/choix de sorts/capacités
  ├── sélection active : activeBuildId + activationRevision
  ├── objectif de progression : targetLevel + génération d’autorisation
  ├── historique physique : PV de référence et gains communs par palier
  └── CharacterSessionState (ID et token conservés)
        état physique actuel
        CharacterBuildSessionState [par build] : préparations/choix de séance
        ResourcePoolState [par réserve canonique]

BuildResourceBinding : (buildId, resourceKey) → ResourcePoolDefinition
ResourcePoolDefinition : propriétaire Character, membres autorisés,
                         règle de maximum/recharge, version de politique
ResourcePoolState : (characterSessionStateId, poolId), consommation, révision
```

### Portée de la personnalité active

**Proposition : sélection active au niveau Character**, cohérente avec l’énoncé « une seule à un instant donné » et avec concentration/inventaire/créatures déjà globaux. Les états de PV et réserves restent propres aux sessions, comme aujourd’hui. La bascule doit publier une `activationRevision` globale, visible par toutes les projections de session : la seule révision du state courant ne suffit pas.

**Décision MJ :** si les sessions représentent volontairement des temporalités indépendantes, préférer une sélection active par state ; il faudra alors expliquer comment une concentration globale et un inventaire commun coexistent avec plusieurs builds actifs. Ne pas déplacer silencieusement tous les PV vers Character pour résoudre ce point. Les pages de campagne hors session doivent afficher un build explicitement sélectionné ou celui du Character, sans lookup arbitraire de session.

### Matrice fonctionnelle

| Donnée | Portée cible proposée | Précision / arbitrage |
|---|---|---|
| ID campagne/personnage, token, participation, joueur affiché | C / C+S pour token et participation | Identifiants existants conservés, pas de compte supplémentaire. |
| Nom, portrait, historique | B | Nom corporel/historique conservable séparément ; portrait de figure de campagne distinct à traiter explicitement. |
| Race et modifications raciales communes | C | Éviter de compter deux fois une ASI raciale dans les scores de build ; choix raciaux communs ou variables à confirmer. |
| Six caractéristiques de base, ASI, dons | B | Les différences de DEX sont admises par le besoin ; « corps commun » n’implique pas FOR/DEX/CON identiques. |
| Ajustements permanents narratifs, tomes consommés | C ou B selon attribution explicite | Garder provenance ; ne pas dupliquer automatiquement l’effet d’un objet consommé sur cinq builds. |
| Classes, sous-classes, niveaux et choix associés | B | Multiclassage indépendant, mêmes contraintes D&D existantes. |
| Compétences, expertises, maîtrises, langues, sauvegardes maîtrisées | B + sources C | Sources raciales et corporelles composées ; choix d’historique propres. |
| Capacités disponibles, actions, résistances passives | B + sources C | Recalcul immédiat, sans conserver les passifs de l’ancien build. |
| Sorts appris, métamagies, manifestations, pacte | B | L’acquisition n’est pas l’autorisation runtime ; progression commune toujours évaluée. |
| Sorts/actions préparés, droit de préparation | B+S | Pas seulement par classe/policy ; rouvrir via repos selon politique. |
| Choix post-repos | B ou C selon source | Le modèle actuel global doit être explicitement partitionné. |
| PV actuels/max/temp., épuisement | C+S pour état ; historique physique C | Maximum commun indépendant du simple changement de build ; convention de progression à définir. |
| Mort, conditions générales, actions déjà consommées | C+S si modélisés | Pas de garantie d’un moteur complet dans ce commit ; ne pas inventer une conservation de champs inexistants. |
| Inventaire, quantité, argent, équipement, charges d’exemplaires | C | Aucune acquisition, perte ou permutation automatique à la bascule. |
| Harmonisation | C pour fait physique, B pour admissibilité | Décider l’effet de la perte d’un prérequis ; ne pas déséquiper ou réharmoniser automatiquement. |
| Progressions Venlee et maximum atteint | C+S pour valeur, C pour attribution/max atteint | Une seule source de vérité ; aucun repos ne remet la progression à zéro. |
| Ressources consommables | Réserves C, B ou sous-groupe explicite | Une même définition peut se lier à des réserves différentes. |
| Dés de vie disponibles | C+S | Nombre commun ; taille du dé et multiclassage à arbitrer. |
| Initiative, ordre et tour courant | C+S | Conserver valeur lancée et position ; recalculer seulement le bonus pour un futur jet. |
| Concentration, effets, invocations | Occurrence C, origine B | Persistance/fin selon règle explicite, snapshots de lancement conservés. |
| Forme sauvage | Transformation C+S, droit/coût B | Ne pas représenter un build par une forme sauvage. |
| Niveau cible / niveaux acquis | C / B | Niveau cible ne remplace pas le niveau réellement acquis pour les prérequis et calculs. |

### Contraintes du modèle

- Chaque build, pool, choix et état de build doit appartenir au même corps ; vérifier ces invariants en service et par contraintes relationnelles lorsque possible.
- Une seule sélection active, vers un build jouable non archivé ; pas de build actif d’un autre Character.
- Un seul build par défaut par personnage ordinaire. Ne jamais agréger les collections de tous ses builds dans les getters historiques.
- Unicité des choix/positions/quotas à la portée appropriée. Les identifiants historiques d’acquisitions restent stables.
- Les pools possèdent des identités stables indépendantes du slug et du nom de la personnalité. Les membres d’un sous-groupe sont explicitement configurés, jamais déduits d’une même classe.
- Pas de double source de vérité durable entre anciennes colonnes et nouveau build. Pendant migration : une seule autorité d’écriture par domaine et un lecteur de compatibilité borné.

## 6. Réutilisation des moteurs et changement atomique

### Contexte explicite

Proposer un contexte contenant `body`, `build`, éventuellement le `CharacterSessionState` fourni par l’appelant et ses `progressionValues`. Les calculateurs purs peuvent ne recevoir que les données utiles. Les mutations reçoivent un contexte validé et verrouillé, pas un Character fictif.

Les parties réutilisables sont les règles de multiclassage, slots, seuils, choix, quotas, calculs de score/CA/armes et résolution des sorts. Il faut adapter leurs accès au titulaire des choix et à l’équipement. `CharacterFeatureReadContext` doit inclure l’identité de build et ne jamais survivre à une mutation. Les services qui ne disposent pas de session conservent leur sémantique sans session.

### Commande de bascule proposée

Endpoint métier dédié derrière le token existant et équivalent MJ, avec `targetBuildId`, révision de sélection attendue, révision du state et identifiant de commande idempotente. Ne pas ajouter `activeBuildId` aux champs librement modifiables du PATCH de state.

1. Vérifier l’accès existant, la campagne, la session et le droit de basculer ; verrouiller/recharger le corps avant de choisir le build.
2. Vérifier le build cible, son statut et les révisions ; déterminer les conséquences de règles validées. Rejeter une commande obsolète, ne pas l’appliquer au build devenu actif entre-temps.
3. Conserver PV, inventaire, progression, initiative et consommations. Ne pas appeler la factory ni une synchronisation qui initialise des réserves au maximum.
4. Appliquer seulement les fins d’effets/concentration explicitement prévues par la politique ; conserver les IDs et snapshots des occurrences maintenues.
5. Mettre à jour la sélection/révision et le reçu dans une transaction. La réponse doit représenter le contexte effectivement adopté et annoncer ses révisions.
6. Retourner le profil actif complet et les métadonnées légères des autres builds ; une répétition de la commande ne consomme rien et ne change rien une seconde fois.

Le protocole doit également couvrir **toutes les commandes dépendantes du build** : lancement, préparation, activation, points de sorcellerie, level up, choix post-repos, etc. Ajouter un build attendu/révision de sélection et une révision de contenu de build, ou un jeton de contexte opaque regroupant ces valeurs. Conserver l’autorisation actuelle des opérations strictement physiques.

### Concurrence et verrous

[`PlayerCharacterAccess`](../backend/src/Service/PlayerCharacterAccess.php#L31) documente corps → session → state → ligne d’action. Les sorts multi-cibles ont une étape préalable : [`CharacterSpellHitPointEffects::lockCharacters`](../backend/src/Service/CharacterSpellHitPointEffects.php#L25) verrouille tous les Character concernés par ID croissant. Le nouveau protocole doit respecter cette étape, puis définir un ordre stable pour builds, states et pools ; il ne suffit pas d’affirmer « verrouiller le Character ».

Pas de boucle qui verrouille A puis B pour une bascule et B puis A pour une autre. Les transactions de repos et de level up qui touchent plusieurs states doivent trier leurs verrous. Prévoir des tests d’interblocage et de rejeu ; ne pas généraliser un retry automatique à une commande non idempotente.

Le rejeu d’un ancien lancement doit retrouver son reçu et son résultat historique, sans relancer le sort sous la nouvelle personnalité. Le format versionné des reçus existants doit rester lisible. Un changement de build ne purge pas les reçus de la session.

## 7. Ressources et repos

### Problème actuel

[`synchronizeResources`](../backend/src/Service/CharacterSessionStateSynchronizer.php#L62) initialise un slug absent au maximum et plafonne les valeurs présentes. Il conserve les entrées historiques ; cela protège l’historique, mais n’est pas une politique de partage. Appliqué successivement à des maxima de builds différents, ce plafonnement peut également faire perdre une réserve lors d’un aller-retour.

`CharacterRestService::resetResources` (ligne 142) recharge les ressources résolues et peut recharger des slugs historiques à partir de leur définition. Le fallback calcule avec le Character courant. `restoreHitDice` (ligne 240) utilise les classes du Character et une allocation commune de récupération ; `restoreSpellSlots` utilise ses maxima. Aucun de ces mécanismes ne connaît les cinq personnalités.

### Politique configurable proposée

| Réserve du besoin | Association proposée, à valider | Réutilisation |
|---|---|---|
| Slots standards | Un pool par niveau de sort partagé explicitement par Enstein, Ribery, Lin. Herbert/Carter ne deviennent pas utilisateurs du pool simplement parce qu’il existe. | `CharacterSpellSlotCalculator` calcule les droits/maxima de chaque build ; politique de pool règle le maximum commun. |
| Points de sorcellerie | Un pool commun Enstein/Ribery. | Dépenses de métamagie et conversion restent les commandes existantes, dirigées vers ce pool. |
| Magie de pacte / arcanums | Pools propres Herbert, distincts des standards et entre niveaux d’arcanum. | Conserver les méthodes de lancement et coûts spécialisés. |
| Conduit divin / Fantôme | Pools propres Lin / Carter. | Même définition et moteur de recharge, autre identité de réserve. |
| Race / Venlee | Pools du corps, si la source est effectivement commune. | Résolution de capacité et seuil inchangée, consommation commune. |
| Objets | Charges et usages de l’exemplaire physique unique. | Ne pas les recopier dans chaque build. |

Le slug reste utilisable dans une projection de compatibilité du build actif, mais la persistance doit résoudre le slug vers **un pool canonique autorisé**. Valider notamment le cas de deux réserves distinctes portant le même slug.

Pour les maxima divergents ou les levels up partiels, le MJ doit choisir : maximum fixe validé, maximum d’une référence désignée, maximum/minimum des membres ou autre convention. Ne pas utiliser implicitement « maximum du build actif ». Une piste sûre est de mémoriser les dépenses par cycle et de calculer le disponible selon la politique ; une autre est un compteur canonique avec maximum stable. Le changement de politique exige une migration explicite des consommations, jamais une recharge automatique.

Les slots créés par conversion (`flexibleCastingBonus`), valeurs stockées telles que Présage, restrictions de dépense et ressources à recharge manuelle doivent garder leurs métadonnées et leur cycle. Initialiser les réserves à l’intégration d’un build selon une règle validée ; l’absence d’une réserve pendant une bascule ne vaut pas droit à une réserve pleine.

### Repos actifs et inactifs

Recommandation soumise au MJ : un repos du corps traite une fois toutes les réserves concernées, y compris celles des builds inactifs ; une réserve partagée n’est traitée qu’une fois. Les objets, PV, concentration, effets et transformation suivent leur cycle commun une seule fois. Les préparations/choix post-repos sont rouverts par build concerné, avec état « à compléter » si nécessaire ; pas de calcul de cinq profils complets pour recharger des pools.

Le code actuel termine la concentration aux deux types de repos et recharge les usages de forme sauvage via `afterRest`. Le lot personnalités doit préserver ce contrat sauf décision séparée. Les progressions ne sont jamais remises à zéro. Une option « seuls les builds actifs récupèrent » est réalisable mais doit être explicite et testée ; ce n’est pas ce que garantit le fallback historique actuel.

## 8. Level up, PV et dés de vie

### Réutiliser le moteur sans répéter ses effets physiques

Le moteur actuel valide classe, multiclassage, sous-classe, ASI/don, formations, choix de sorts et capacités dans une transaction. Il n’a pas un modèle de brouillon multi-personnalités. [`CharacterLevelUpService`](../backend/src/Service/CharacterLevelUpService.php#L66) vérifie que l’autorisation appartient exactement au Character ; aux lignes 169–176 il synchronise les états puis désactive `levelUpAllowed`.

Proposition : une autorisation commune fixe un **niveau cible** et une génération. Chaque build conserve son niveau acquis et sa progression vers cette cible. Le même moteur s’exécute pour un build donné, avec les mêmes validateurs, mais l’autorisation et l’application des deltas physiques sont extraites du couplage « une montée = consommer le booléen du state ».

Exemple : cible 14, Enstein a validé 14, les quatre autres restent à 13. Ne pas leur donner le bonus de maîtrise ou les capacités du niveau 14 par le seul niveau cible. Les choix sont indépendants, y compris pour Enstein/Ribery ayant la même classe. Un second envoi du même level up ne crée pas une deuxième position ni un second gain physique.

**Décision MJ :** permettre de jouer les builds encore à 13, ou interdire la bascule vers eux jusqu’à rattrapage. Recommandation technique : conserver les derniers builds complets jouables et afficher le rattrapage ; un brouillon inachevé ne remplace pas le build acquis. Un formulaire commencé doit rester épinglé à son build, même si une autre page bascule la personnalité. Le serveur revalide sa version au commit.

### PV communs

Le moteur actuel recalcule les PV avec la CON et les capacités passives du build. Les cinq fiches à 109 PV ne suffisent pas à établir une formule commune, surtout avec des classes et bonus différents. Il faut choisir une politique physique : total validé et gains communs par palier, build de référence, ou autre règle MJ.

Proposition : conserver l’historique des gains de chaque build pour sa fiche et un historique distinct des **gains effectivement appliqués au corps**, unique par palier/génération. La validation d’un build ne guérit pas cinq fois et ne reconstitue pas cinq pools de dés. Le traitement des changements de CON, des bonus de PV passifs et du maximum lors d’un rattrapage est une décision explicite. Un maximum inconnu reste inconnu tant que son historique n’a pas été régularisé ; ne pas remplir artificiellement les gains manquants pour obtenir 109.

Le moment d’application du gain commun (première validation, validation MJ indépendante, ou toutes les fiches terminées) est à valider. Une correction après coup doit être tracée, pas recalculée silencieusement à la prochaine bascule.

### Dés de vie

Le stockage actuel est par type de dé (`d6`, `d8`…), tandis que le besoin demande un nombre disponible commun. Partager seulement un compteur et tirer le type du build actif permet potentiellement de dépenser des d8 après avoir joué ensorceleur ; conserver deux stocks permettrait de doubler le nombre disponible. Aucun des deux ne doit être choisi implicitement.

Options à valider : dés physiques fixes indépendants des builds ; compteur commun avec taille du dé actif ; ou registre de dés identifiés avec une correspondance explicite entre niveaux de builds. La dernière option est plus complexe mais peut couvrir le multiclassage. Dans tous les cas, une dépense réduit le budget commun, une bascule ne le restaure pas et un repos ne récupère pas une allocation par personnalité.

### Annulation

Une validation de niveau reste atomique : une erreur de choix annule toutes ses écritures. Un brouillon peut être abandonné sans toucher au build acquis. Le retour après un niveau validé n’est pas un simple DELETE : il affecte acquisitions, remplacements, gains physiques et consommations ; prévoir un workflow de correction MJ traçable, distinct de la première livraison.

## 9. Combat, effets, concentration et créatures : scénarios

| Scénario | Contrainte technique | Décision de règles / proposition |
|---|---|---|
| Enstein utilise son action puis Carter prend le contrôle | Même combattant, même tour, aucun événement « nouveau tour ». Le compteur d’action n’est pas modélisé de manière générale dans le code examiné. | Coût et moment de bascule, limite par tour ; si un compteur est ajouté ultérieurement, il appartient au corps. |
| Lin porte armure et bouclier, puis Enstein | Garder les mêmes exemplaires et flags ; recalculer CA, scores et maîtrises avec le build actif. `CharacterWeaponCalculator` traite la maîtrise des armes ; cela ne prouve pas une interdiction complète d’incanter en armure non maîtrisée. | Définir les restrictions d’équipement et vérifier leur couverture avant d’annoncer une automatisation. Aucune permutation automatique d’équipement. |
| Herbert lance Convocation de démon majeur puis bascule | Conserver le groupe, ses PV, son contrôle, sa révision et les IDs de lancement/concentration. `SpellInvocationCasting` capture les profils au lancement. | Maintien du lien/contrôle, fin manuelle ou automatique selon règle. La documentation lot 2 donne un exemple de configuration manuelle, pas la preuve que ce sort est configuré en base. |
| Lin maintient une concentration puis bascule | Un seul slot de concentration du corps. Conserver ou terminer l’occurrence exacte via le moteur existant, jamais créer une concentration par build. | Le changement interrompt-il la concentration ? Quel modificateur pour un futur jet ? Tracer l’origine sans recalculer le lancement historique. |
| Frank est inconscient | Les PV restent inchangés ; `current=0` ne représente pas à lui seul toutes les causes de l’état inconscient. | Qui peut basculer, à quel coût et dans quels états ? Pas d’autorisation implicite parce qu’un sélecteur est affiché. |
| Résistance passive de l’ancienne personnalité | Recalculer `damageAffinities` à partir du nouveau build + race/objets/effets persistants. | Ne pas conserver une résistance de classe disparue ; le périmètre des effets persistants reste à préciser. |
| Effet temporaire sur scores/capacités | Conserver la cible physique et l’occurrence versionnée ; réévaluer les contributions supportées avec le nouveau contexte. | Effet fixé au lancement ou dépendant du titulaire actuel ? N’automatiser que les mécanismes déjà supportés et les politiques validées. |
| Carter utilise Marche fantôme puis bascule | Pas de règle générique `personality-changed` dans `removeOnEvent` aujourd’hui ; celui-ci connaît repos et changement d’équipement. | Fin, maintien ou suspension ? Une suspension ne doit pas être simulée par suppression puis recréation : durée, coût et provenance seraient perdus. Disponibilité réelle de cette capacité à vérifier dans le catalogue avant intégration. |
| Capacité raciale ou de Venlee utilisée | Même progression et pool commun ; le nouveau build ne doit pas bénéficier d’une seconde utilisation. | Les choix associés à la capacité sont-ils eux aussi communs ? |
| Familier, destrier ou invocation persistante d’un build inactif | Le panneau doit rester accessible si le corps possède des créatures, indépendamment de la classe active. Respecter contrôle joueur/MJ, présence et politiques de fin. | Qui conserve le contrôle après bascule ? Ne pas détruire un familier simplement parce que le sort n’est plus connu du build actif. |
| Forme sauvage active lors de la bascule | Préserver séparation PV normaux/PV de forme, snapshot et usages. L’exécuteur actuel interdit l’incantation si `wildShape.active` existe. | Interdire la bascule, terminer la forme ou la conserver avec règles explicites ; aucun recyclage de la forme pour stocker les personnalités. |

Les bonus de créatures calculés au lancement (`SpiritScaling`, `InvocationCasterBonus`, `ShepherdInvocation` appelés dans `SpellInvocationCasting`, lignes 81–87) doivent rester des snapshots, sauf règle de recalcul explicitement prévue. Les effets créés par l’ancien build ne deviennent pas de nouvelles occurrences à chaque retour.

## 10. Frontend : flux, interfaces et réponses obsolètes

### Cartographie

| Zone | Fichiers et comportement vérifiés | Adaptation proposée |
|---|---|---|
| Route joueur et API | [`app.routes.ts`](../frontend/src/app/app.routes.ts#L39), [`character-session-state-api.service.ts`](../frontend/src/app/core/services/character-session-state-api.service.ts#L166) : campagne/session/token ; réponses profil + state. | Garder route/token ; ajouter sélection active, révisions et liste légère de builds. |
| Chargement portail | [`player-portal.ts::loadCharacter`](../frontend/src/app/features/player-portal/player-portal.ts#L715) : hydrate de nombreux signals séparés ; `loadGeneration` filtre les réponses. | Adopter ensemble toutes les données dépendantes du build, avec un contexte unique. |
| Header et onglets | [`player-portal.html`](../frontend/src/app/features/player-portal/player-portal.html#L23), `player-portal-tabs`, composants `character-statistics`, `character-features`, `player-spells`, `character-resources`, `character-magic-items`, `player-turn`. | Sélecteur uniquement si plusieurs builds jouables ; conserver les composants, leurs inputs et le comportement compact. Le header actuel affiche le nom ; portrait issu de la définition dans le mapper. |
| Modèles et mapping | [`character.model.ts`](../frontend/src/app/core/models/character.model.ts#L97), `character-api.service.ts`, [`character-api.mapper.ts`](../frontend/src/app/core/mappers/character-api.mapper.ts#L319). | `id` reste celui du corps ; ajouter `activeBuildId` et métadonnées distinctes. Ne pas utiliser nom/classe comme clé. |
| État local | [`CharacterStateService::initialize`](../frontend/src/app/core/services/character-state.service.ts#L29) : clé localStorage campagne/Character ; BroadcastChannel générique. Le portail appelle avec `false, false` ligne 815 pour ignorer les snapshots locaux non versionnés. | Préserver cette protection ; aucun snapshot d’ancien build ne doit être réinjecté via stockage local. |
| Sauvegarde | [`initializeRemoteSynchronization`](../frontend/src/app/features/player-portal/player-portal.ts#L852) : délai 400 ms, `concatMap`, génération et révision locale ; 409 recharge. | Vider/invalider les intentions obsolètes à la bascule ; ne pas transformer un PATCH ancien en modification du nouveau build. |
| Polling joueur | [`refreshCharacterIfChanged`](../frontend/src/app/features/player-portal/player-portal.ts#L963), polling 30 s et retour de visibilité ligne 1023 ; repos en attente interrogé toutes les 5 s. | Ajouter révision de sélection/build aux gardes ; rafraîchir immédiatement après bascule, ne pas attendre 30 s. |
| Modales de sorts/actions | `spell-cast-dialog`, `player-spells`, `spell-quick-list`, `player-turn`, sélections de capacités/préparation. | Fermer ou invalider les formulaires dépendants de l’ancien build ; l’annulation HTTP seule ne garantit pas l’annulation serveur. |
| Level up | [`character-level-up-page.ts`](../frontend/src/app/features/character-level-up-page/character-level-up-page.ts#L31), `features/campaign-characters/components/character-level-up`, `CharacterLevelUpRequestResolver` côté serveur. | Réutiliser le formulaire et les previews ; épingler build/révision et afficher acquis/cible/état de chaque personnalité. |
| Administration | `campaign-characters`, `character-roster`, `character-builder`, `character-detail`, `character-profile`, `character-training`, `character-feature-choices`, `character-spellbook`, pages de révision de sorts. | Une entrée de roster, navigation de builds dans le détail ; chaque mutation de construction cible un build explicite. Les possessions restent au niveau corps. |
| MJ | [`session-characters.ts`](../frontend/src/app/features/control-dashboard/components/session-characters/session-characters.ts#L262) : polling 60 s, profils détaillés à la demande, gardes de requêtes ; résumés créatures avec epochs propres. | Garder projection légère et protections ; afficher personnalité active sans multiplier les cartes. Invalider une modale de statistiques ouverte lors d’une bascule. |
| Initiative/écran partagé | `initiative-control`, `control-dashboard`, `live-session.service.ts`, `live-session-state.model.ts`; participants stockent nom/image et Character ID. | Mettre à jour le libellé/portrait si décidé, sans modifier ID, résultat, index, round ou ordre. Le fichier `main-display.html` sélectionné dans l’IDE n’est pas modifié par cet audit. |

### Protocole UI recommandé

Avant la bascule, terminer la sauvegarde locale autorisée ou rendre son échec visible ; empêcher les nouvelles actions dépendantes du build tant que la commande est en cours. Une bascule ne doit pas perdre silencieusement des dégâts ou dépenses en attente. L’invalidation des requêtes de lecture est immédiate ; pour une mutation en vol, attendre sa réponse ou traiter le conflit de révision côté serveur.

À réception, adopter un snapshot cohérent : identité affichée, scores, formations, bonus de maîtrise, classes, dons, capacités, actions, sorts, ressources projetées, résistances, CA, armes, effets, droits de préparation/level up et métadonnées. Préserver les données physiques renvoyées par le serveur. Les mises à jour sont actuellement répétées dans plusieurs callbacks du portail ; un point d’adoption commun, limité à ce besoin, évitera un mélange ancien/nouveau. Ne pas profiter de ce lot pour refondre toute la page.

Garder une génération de requête et vérifier le contexte serveur. Un simple contrôle `token === currentToken` est insuffisant puisque le token ne change pas. Les réponses d’aperçu d’invocation, catalogue filtré, préparation, inventaire enrichi et options de level up doivent elles aussi être contextualisées. Une réponse de commande peut annoncer une réussite historique sans autoriser l’affichage de son ancien profil comme profil courant.

## 11. Équipement de départ et autres dépendances

Le builder examiné crée l’identité, applique race/scores et appelle le premier level up ; il ne constitue pas une garantie d’un système de sacs de départ idempotent. Les achats/acquisitions physiques passent par `CharacterInventory`. Ajouter une personnalité ne doit pas appeler automatiquement un futur flux d’attribution d’équipement de départ.

Proposition pour ce futur chantier : un droit d’attribution physique consommé au niveau corps, lié à un événement de création validé, distinct du choix de classe/historique. Une révision de build ou l’ajout de Lin/Carter ne réémet pas le sac. Les capacités et formations d’historique restent de build ; ne pas les confondre avec une attribution d’objets.

Dépendances à intégrer : choix génériques de capacités, sorts de capacités et historiques de révision ; choix post-repos ; effets permanents de PV et ajustements de scores ; ressources spéciales/slots temporaires ; harmonisation, infusions et tomes de pacte ; invocations/familiers/destriers ; contexte de lecture optimisé et dashboard. Aucun besoin de lancer une architecture multi-utilisateur ou un moteur général de combat pour livrer les personnalités.

## 12. Migration progressive et intégration des fiches

### Migration technique proposée

1. **Inventaire et sauvegarde hors de ce lot.** Recenser FK Doctrine et DBAL, contraintes, JSON et références corporelles ; capturer une sauvegarde restaurable et un manifeste des IDs/comptages/valeurs. Faire ces essais sur une copie isolée autorisée, jamais directement sur Frank en production.
2. **Extension additive.** Créer les structures de builds et leur build par défaut ; ajouter les références de build sans supprimer les anciens liens. Rattacher les acquisitions existantes au build initial en conservant leurs IDs et chaînes de remplacement. Ne pas migrer les catalogues globaux.
3. **Portage domaine par domaine.** Adapter lecteurs et écrivains ensemble, mettre à jour contraintes de portée et tests d’équivalence. Tant qu’un domaine n’est pas prêt, ne pas activer plusieurs builds pour un personnage. Aucun mécanisme de double écriture non borné.
4. **État runtime.** Migrer préparations et choix propres au build initial ; associer les ressources à des pools en préservant compteurs, métadonnées, bonus de slots et reçus. Laisser PV, progression et propriétaires d’objets/effets/créatures en place.
5. **Activation contrôlée en développement.** Fixtures temporaires d’un corps/cinq builds ; comparer les projections du build initial à l’avant-migration. Puis intégrer de vraies fiches seulement après autorisation distincte et vérification de leur complétude.
6. **Consolidation différée.** Retirer les colonnes/lectures transitoires seulement après validation et période de compatibilité. Aucune suppression d’acquisition pour « nettoyer » le build OG.

Un backfill doit être rejouable sans doublon : contrainte unique pour le build initial, affectation des seules lignes non migrées, contrôles d’appartenance et rapport des anomalies. Une seconde exécution ne doit pas modifier les valeurs. La liste définitive des contraintes doit être vérifiée sur le schéma effectivement déployé avant toute migration : cet audit n’a pas consulté la base.

### Réversibilité réaliste

Avant des écritures multi-builds, revenir au lecteur historique est envisageable en conservant les nouvelles tables. Après divergence, une ancienne version ne sait plus interpréter les choix multiples : désactiver la sélection et conserver les données est possible, supprimer les tables ou faire un `down` destructeur ne l’est pas. Préparer un mode de maintenance/retour borné ou une restauration coordonnée ; une restauration ancienne ferait perdre le jeu intervenu depuis.

### Cas Frank et remaniement OG

Préserver le Character historique, ses states/tokens, figures, inventaire, argent, progression et maximum atteint, effets, concentration, créatures et historiques. Ne pas remplacer ses niveaux Occultiste 2 / Ensorceleur 11 par suppression puis insertion sans conserver leurs références.

Le besoin exprime simultanément un ancien build OG à préserver et un nouvel OG ensorceleur 13. Proposition : conserver l’ancienne construction archivée et créer une révision de build jouable, ou un nouveau build remplaçant avec filiation explicite. Cela peut produire **cinq personnalités jouables plus une construction historique archivée**, sans sixième entrée de campagne. `CharacterSpellRevision` aide pour l’historique de sorts, mais n’est pas à lui seul un moteur de révision de l’ensemble du personnage.

### Données nécessaires aux cinq fiches

- IDs/slugs exacts des références race, classes/sous-classes et historiques ; vérifier leur disponibilité et visibilité dans le catalogue de campagne.
- Décomposition des scores fournis : base, racial, ASI, dons, ajustements narratifs et objets. Les scores finaux ne permettent pas de reconstruire cette provenance.
- Niveaux dans leur ordre, choix de sous-classe, gains de PV historiques connus et méthodes ; convention physique justifiant 109 PV et sa future progression.
- Dons, compétences/expertises, armes/armures/outils, langues et toutes les sélections raciales/d’historique/de capacité, avec sources.
- Sorts connus, remplacements, préparés, arcanums, caractéristique de lancement de grants, métamagies, manifestations, faveur de pacte et éventuel tome existant.
- Portraits et noms ; statut de publication souhaité sur figures et initiative.
- Matrice des pools, compteurs initiaux réellement disponibles et règles de repos ; pas de valeurs « pleines » par défaut sans validation.
- État actuel des PV/dés, objets équipés/harmonisés, concentration, effets, créatures et progression Venlee ; aucune hypothèse de slug ni d’ID personnel dans le code.
- Politique de level up partiel, de bascule et de persistance des effets, validée par le MJ.

## 13. Performances et risques

### Conception et mesure

Charger le corps, **un seul build actif**, ses choix et les données communes nécessaires. Pour les autres builds : ID, nom, portrait, niveau acquis et statut suffisent ; requête dédiée de métadonnées sans charger toutes les collections. Éviter le fetch join simultané de plusieurs collections qui produit un produit cartésien. Les listes MJ restent fondées sur les states corporels ; le répertoire de sorts complet reste absent de la projection dashboard.

Le nouveau contexte de règles reste limité à la projection. Toute éventuelle clé de cache inclut corps, build, révisions pertinentes, contexte de progression, visibilité et version de catalogue ; ne pas introduire un cache global uniquement indexé par Character ID. Les modifications d’objets/effets peuvent déjà changer le profil sans modifier la révision du state : la bascule n’autorise pas à supprimer les rafraîchissements actuels.

Réutiliser le banc local existant : [`BENCHMARK.md`](../backend/tools/performance/BENCHMARK.md#L1), `benchmark.php`, `http.php`, `verify-http.php`, `report.php`, [`dashboard.php`](../backend/tools/performance/dashboard.php#L1). Il prévoit mesures de services/projections, comparaison HTTP et garde de lecture seule. Les IDs d’exemple de sa documentation ne sont pas une sélection valide automatique pour cette étude.

Plan futur :

1. Capturer avant/après sur mêmes fixtures et environnement : un personnage ordinaire, un corps avec cinq builds, chacun des cinq comme actif, puis une session avec plusieurs personnages/effets/créatures.
2. Mesurer séparément chaud/froid, modes instrumenté et chronométré : nombre SQL, répétitions, appels resolver/répertoire de sorts, CPU, durée serveur/HTTP, mémoire et taille JSON. Médiane/p95/max sur séries reproductibles ; les cinq répétitions historiques sont insuffisantes pour une conclusion fine sur p95, prévoir au moins 30 mesures stables pour la comparaison principale.
3. Couvrir profil initial, polling sans changement, bascule aller-retour, dashboard, modale détaillée, préparation et reprise après conflit. Les bascules/levels up se mesurent sur une base de test autorisée, pas avec le banc de lecture seule sur des personnages réels.
4. Tester requêtes concurrentes : deux bascules, bascule/lancement, bascule/PATCH retardé, bascule/repos, level up/polling, sorts multi-cibles croisés. Mesurer temps d’attente et deadlocks.
5. Vérifier les payloads en plus des temps : équivalence du build par défaut, mêmes valeurs physiques et mêmes droits. Compter explicitement les profils complets construits : un par réponse joueur, jamais cinq.

Critères proposés à fixer au lot de mesure : zéro répertoire de sorts sur le dashboard ; coût des builds inactifs limité aux métadonnées ; aucune croissance des calculs complets proportionnelle au nombre de builds. Un seuil de régression de latence (par exemple 10 % après contrôle du bruit) doit être validé sur la baseline, pas présenté comme déjà mesuré. Aucun chiffre de performance nouveau n’est revendiqué par cet audit.

### Registre des risques

| Risque | Gravité | Réduction |
|---|---|---|
| Réinitialisation de réserves ou PV par synchronisation/factory | Critique | Pools persistants, aucune initialisation dans la bascule, tests aller-retour dépensé/épuisé. |
| Écrasement de choix entre Enstein et Ribery | Critique | Clé build explicite, notamment DBAL, préparations et fenêtres de remplacement. |
| Ancienne commande exécutée sous nouveau build | Critique | Contexte attendu contrôlé sous verrou, reçus compatibles, génération UI. |
| Perte historique lors du remaniement OG | Critique | Archiver construction/provenances, conserver FK, aucun remplacement destructif. |
| Double concentration ou propriétaire de créatures incorrect | Élevée | Occurrences et propriétaire corporels uniques ; origine build séparée. |
| PV/dés gagnés cinq fois | Critique | Événement physique unique par palier, séparé du niveau de chaque build. |
| Ressources inactives rechargées avec un mauvais maximum | Élevée | Repos sur pools canoniques et politique explicite ; pas de fallback sur le build actif. |
| Régression personnage ordinaire | Élevée | Build initial transparent, fixtures représentatives, comparaison des projections et commandes. |
| Membres techniques exposés en B | Élevée | Restriction dans les requêtes et routes, jamais seulement dans Angular. |
| Deadlocks entre corps/cibles/states/pools | Élevée | Ordre global compatible avec sorts multi-cibles, tests concurrents. |
| Coût portail multiplié par cinq | Élevée | Hydrater un build, métadonnées séparées, instrumentation dédiée. |
| Portée active globale/session ambiguë | Élevée | Décision avant schéma ; ne pas fusionner états de séances sans produit explicite. |

## 14. Stratégie de tests proposée

Les tests ci-dessous sont à développer/exécuter dans des lots autorisés. Leur présence dans ce rapport ne signifie pas qu’ils passent aujourd’hui.

| Famille | Cas et assertions indispensables |
|---|---|
| Compatibilité | Un seul build : JSON utile et commandes équivalents, aucun sélecteur visible, même token/ID ; multiclassé, historique de PV incomplet, progression réversible et irréversible. |
| Isolation | Cinq builds dont deux même classe/sous-classe/policy ; scores, formations, sorts, choix, post-repos et historiques distincts ; pas de sélection étrangère visible. |
| Bascule | Aller-retour répété après dépenses : PV actuels/max/temp., inventaire, quantités, argent, progression et budgets inchangés ; seule la construction affichée change. |
| Autorisations | Token invalide/non participant, session fermée, MJ d’une autre campagne, build d’un autre corps, build archivé/incomplet, commande directe forgée ; vérifier joueur et MJ. |
| Pools | Partagé/individuel/sous-groupe, même slug sur deux pools, membre non autorisé, maxima différents, réserve à zéro, métadonnées/slots temporaires ; pas de recharge à l’activation. |
| Repos | Court/long : pool partagé une fois, inactifs selon politique, droits de préparation propres, objets une fois, progression conservée, pas cinq récupérations de dés. |
| Level up | Cible 14 avec 1/5 puis 5/5 terminés, multiclassage, erreur atomique, double submit, brouillon et changement de personnalité, gain physique une seule fois ; historiques nullable conservés. |
| Équipement | Lin → Enstein en armure/bouclier : mêmes objets/flags, statistiques et admissibilité recalculées ; harmonisation, tome de pacte, grimoire et infusion avec origine de build. |
| Combat | Un participant, même résultat/index/round après bascule ; pas de reset des compteurs si ajoutés ; noms/portraits actualisés sans duplication. |
| Effets/concentration | Même occurrence, fin exacte selon politique, ancienne demande de fin ne supprime pas une nouvelle concentration ; effet externe sur le corps, résistance passive perdue, effet maintenu d’ancien build. |
| Créatures/transformation | Invocation/familier/destrier persistants, groupes MJ/joueur, révisions propres et snapshots inchangés ; retour de forme sauvage/PV de forme ; renouvellement et fin après bascule. |
| Concurrence | Deux bascules opposées, PATCH ancien retardé, lancement contre bascule, repos contre bascule, level up et multi-cibles ; un résultat autorisé, conflit propre ou rejeu idempotent, jamais double coût. |
| Angular | HTTP contrôlé avec réponses dans l’ordre inverse, ancien dialog/preview, sélection gardée sur bon build, state local non réinjecté, tout le profil adopté ensemble, conflits visibles sans perte silencieuse. |
| Migration | Backfill deux fois, IDs/FK/compteurs/provenances inchangés ; aucune acquisition de sac ; ancien OG archivé ; politique de retour après divergence vérifiée. |
| Performance | Profils complets construits, SQL, payload, polling/dashboard et mesures comparées selon section 13. |

Points d’appui existants : `backend/tests/Integration/CharacterAcquisitionTest.php`, `CharacterFeatureChoicesTest.php`, `ControlledCreatureTest.php`, `GenericSpellEffectCastingTest.php`, `TemporaryEffectsTest.php`, `PermanentHitPointEffectsTest.php`, `PermanentAbilityAdjustmentsTest.php`, `ItemInfusionsTest.php` ; tests unitaires `WildShapeSessionServiceTest`, `WildShapeRules2014Test`, `CharacterWeaponCalculatorTest`, `CharacterArmorClassTest`, `CharacterInventoryTest`, `MetamagicReceiptTest`. Scripts ciblés de `backend/tools/test-level-up-*`, `test-spell-slot-synchronization.php` et `test-progression-spell-acquisition-cases.php` à relire avant exécution pour leurs fixtures et effets de bord.

Côté Angular, étendre les tests du portail, des modales de sorts/effets, du level up, de `controlled-creatures` et `session-characters-dashboard.spec.ts`. Ajouter une recette navigateur ciblée joueur/MJ à deux onglets : elle est nécessaire en plus du build. En fin de chaque lot de code : tests du domaine, `lint:container`, build Angular si concerné, `git diff --check` ; validation de schéma sur base de test appropriée, jamais `schema:update --force`.

## 15. Lots progressifs et décisions à valider

### Découpage proposé

Complexité qualitative : **M** = domaine limité ; **E** = plusieurs couches ; **TE** = couplages transversaux et migration sensible. Ce ne sont pas des estimations calendaires.

| Lot | Résultat et critère de sortie | Dépendances | Complexité |
|---|---|---|---|
| 0 — présent audit | Architecture et décisions examinées ; aucune activation. | Aucune | E |
| 1 — contrats et baseline | Trancher portée active, PV/dés, pools, repos, effets ; contrat de contexte/versions ; fixtures et mesures de référence. | Validation lot 0 | E |
| 2 — build par défaut et stockage | Extension additive, affectation des choix existants, contraintes/DBAL ; personnage ordinaire strictement équivalent. Plusieurs builds encore désactivés. | 1 | TE |
| 3 — lecture et édition de builds | Moteurs existants contextualisés par domaines, construction/choix indépendants, administration d’un seul corps. | 2 | TE |
| 4 — runtime : pools, PV, repos | État partagé/propre explicite, dépenses et recharge correctes, historique physique unique ; aucune recharge lors d’un changement de contexte de test. | 3 + règles MJ | TE |
| 5 — bascule atomique et cycles | Commande, versions/reçus, concentration/effets/créatures/forme sauvage, compatibilité multi-cibles. | 4 | TE |
| 6 — portail et MJ | Sélecteur conditionnel, profil atomique, anciens dialogues neutralisés, roster/initiative/projection légère conservés. | 5 | E |
| 7 — level up indépendant | Cible commune, validations indépendantes, rattrapage, un gain physique ; mêmes moteurs. | 3–5 | TE |
| 8 — intégration des fiches et recette | Données complètes validées, OG historique préservé, tests à deux onglets et mesures avant/après ; livraison distinctement autorisée. | 6–7 | E à TE selon données |
| 9 — retrait des compatibilités | Nettoyage ciblé après stabilité et plan de retour éprouvé ; aucun historique effacé. | 8 + période d’observation | E |

Chaque lot transversal doit être subdivisé en petits patches par domaine (lecteur/écrivain/test), plutôt qu’un remplacement global des signatures ou collections. Les lots 3/7 réutilisent le moteur de level up : il n’y a pas de second moteur spécialisé « Frank ».

### Décisions MJ bloquantes avant schéma ou activation

1. Personnalité active globale au Character ou propre à chaque session ? Comportement des pages de campagne hors session ?
2. Qui peut basculer, quand, avec quel coût, quelles limites, et en étant inconscient ? Autorisation MJ ponctuelle nécessaire ou libre ?
3. Origine des 109 PV communs, gains physiques futurs, traitement de CON/bonus passifs et moment d’application d’un niveau commun ?
4. Dés de vie : taille, correspondance multiclassée, dépenses/récupération et effet d’un rattrapage ?
5. Validation des sous-groupes de ressources proposés, règle des maxima divergents et des slots temporaires ; initialisation des nouvelles réserves après intégration ?
6. Repos des builds inactifs, préparation et choix post-repos ; un build doit-il finir ces choix avant d’être jouable ?
7. Concentration, invocations, familiers/destriers et Marche fantôme : maintien, perte de contrôle, fin ou suspension à la bascule ?
8. Forme sauvage active et changement de personnalité : interdiction, fin ou coexistence ?
9. Harmonisation, prérequis d’équipement, ajustements permanents et consommables de caractéristiques : communs ou propres ?
10. Niveau cible partiellement atteint : builds encore au niveau précédent jouables ? Politique de correction/annulation après validation ?
11. Choix raciaux et choix de capacités Venlee communs ou propres, au-delà de leur attribution et de leurs réserves communes ?
12. Présentation du nom/portrait sur figures, initiative et archives ; conservation d’une construction OG archivée distincte des cinq personnalités jouables ?

**Limite de livraison du lot 0 :** ce rapport prépare la décision. Il ne modifie aucun comportement applicatif et ne remanie aucune fiche. Toute implémentation, migration ou intégration des personnages attend la validation du chantier et de ses règles.
