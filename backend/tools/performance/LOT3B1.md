# Lot 3B.1 — conception de la vérification de fraîcheur

Analyse ciblée sur `audit/performance`, référence `f5d68eb`. Documents réutilisés :
BENCHMARK, LOT1C, LOT2 et LOT3A3. **Conception uniquement** : aucun code applicatif,
migration, benchmark ou test exécuté. Les noms de services et tables proposés
ci-dessous ne désignent pas des mécanismes déjà installés.

## Décision recommandée

Conserver `CharacterSessionState.revision` pour la concurrence des mutations.
Ajouter une **version de lecture indépendante**, composée de :

- un compteur transactionnel par propriétaire de campagne, couvrant ses données
  de jeu et ses références privées ;
- un compteur transactionnel des références publiques partagées ;
- l'identité du contexte personnage/session et une génération de contrat/déploiement.

Le compteur propriétaire est volontairement large : une action d'un autre
personnage du même MJ peut invalider le portail. Cela évite une propagation
fine entre personnages, sessions, effets, objets et catalogues. Les propriétaires
distincts restent séparés ; seules les références réellement publiques invalident
tous les propriétaires. Aucun cache de résultat métier n'est introduit.

Recommandation pour couvrir les écritures : déclencheurs PostgreSQL sur une liste
explicite de tables, avec résolution de leur propriétaire ou de leur portée publique.
Un listener Doctrine seul ne couvre pas les écritures DBAL déjà présentes.
La migration correspondante relève du **futur lot 3B.2**, soumis à validation.

## 1. Ce qui existe réellement

- `Entity/CharacterSessionState.php:24` : `#[ORM\Version]`, entier initialisé à 1.
  Doctrine l'incrémente lors d'un UPDATE ORM de cette entité, pas lors d'une
  modification arbitraire de ses relations. Un UPDATE SQL direct ne bénéficie
  pas automatiquement de ce mécanisme.
- `setState()` et `setParticipating()` touchent `updatedAt`. `setLevelUpAllowed()`
  ne touche pas ce timestamp, mais un changement persisté incrémente la version
  ORM. Les timestamps ne sont donc pas des versions exhaustives interchangeables.
- `Service/CharacterSessionStateSerializer.php` expose cette seule `revision`
  au milieu d'une projection beaucoup plus large : personnage, campagne/session,
  ressources, sorts et effets avec identité/nom de leur source.
  `PlayerSpellManagement::view()` expose également la révision de session.
- `Character` n'a pas de révision globale du profil. `GameSession.updatedAt` et
  certains timestamps de références existent, sans propagation universelle.
  Les versions de politiques/règles de sorts sont des versions métier locales.
  Aucun mécanisme général ETag/invalidation de profil trouvé dans `src`/`config`.
- `PlayerCharacterAccess` vérifie le token et la participation ; les mutations
  recontrôlent l'accès sous verrou (ordre documenté : personnage, session, état,
  ligne d'action). La fraîcheur ne remplace jamais ces contrôles ni les 409.
- Frontend, `player-portal.ts` : génération de chargement, `serverRevision`, révision
  locale, `refreshPending`, garde pendant sauvegarde/repos, sérialisation des PATCH
  par `concatMap`, rejet des réponses dépassées. Le profil dérivé est adopté même
  à révision égale. LOT3A3 ajoute visibilité, invalidation différée et protection
  des lectures de gestion des sorts. Garder ces protections.

## 2. Matrice des invalidations

« Partiel » signifie qu'un parcours peut toucher une session, sans couvrir tous
les changements de cette famille ni tous les portails concernés. P = compteur
propriétaire ; R = références publiques, ou P si la référence est privée.
Les chemins cités sont présents dans `backend/src` ; la matrice est un inventaire
des familles, pas encore le manifeste exhaustif de déclencheurs.

| Famille / chemins constatés | Révision actuelle suffisante ? | Couverture à ajouter |
| --- | --- | --- |
| PV, états, progression courante, ressources/emplacements : `CharacterSessionStateController`, `CharacterSpellCastExecutor`, conversion/récupération de slots | Oui pour l'état ORM modifié ; pas pour les définitions dérivées | P sur état et sources dérivées |
| Inspiration : `CharacterInspirationService::changeLocked` | Oui sur ce chemin : touche explicitement toutes les sessions du personnage | P sur `character` aussi, pour ne pas dépendre de cet appel particulier |
| Repos : `CharacterRestService`, `RestRequestController` | Partiel : état courant touché, objets/usages/effets également écrits | P sur toutes les tables modifiées ; polling des décisions indépendant |
| Aube : `CharacterMagicItemController::rechargeDawn`, `MagicItemRechargeService` | Non garanti : recharge d'objets/usages hors état | P sur objets possédés et compteurs d'utilisation |
| Autorisation MJ de niveau / participation | Oui pour changements ORM de la ligne d'état | P ; accès revalidé à chaque lecture |
| Montée de niveau : `CharacterLevelUpService`, `synchronizeAfterLevelUp` | Partiel : synchronise les sessions, mais ce n'est pas l'unique chemin d'édition | P sur niveaux, personnage et associations |
| Classes/multiclassage, caractéristiques, dons, maîtrises/langues/expertises | Non universel : éditions des entités/associations du personnage | P ; R/P pour leurs définitions et règles |
| Capacités/choix, affectations de progressions, effets personnalisés : `FeatureChoiceReader` côté lecture, services/contrôleurs d'attribution et `CharacterSessionStateSynchronizer` | Partiel : certains changements synchronisent l'état, d'autres modifient seulement règles/choix | P sur choix/attributions ; R/P sur définitions, paliers et conditions |
| Effets actifs et sorts multi-cibles : `CharacterActiveEffectService`, `CharacterSpellHitPointEffects` | Partiel : états ciblés touchés, mais projection dépend aussi des lignes d'effets et du nom de la source | P des contextes affectés ; portée large couvre les autres personnages du même MJ |
| Inventaire, équipement, harmonisation, charges : `CharacterInventory`, contrôleurs d'objets, `ItemInfusions` | Non : `synchronizeHitPointsForCharacter` ne touche l'état que si les PV synchronisés changent | P sur possessions, usages, infusions, effets et relations ; R/P sur catalogue |
| Sorts acquis/substitués/historiques : `CharacterSpellAcquisitions`, `CharacterSpellSubstitutions` | Partiel : parcours joueur touche l'état, éditions MJ/DBAL non couvertes uniformément | P sur acquisitions/retraits/choix et leurs associations |
| Préparation : `CharacterSpellPreparation`, `PlayerSpellController` | Oui sur le parcours joueur utilisant `setState` ; insuffisant pour les options et sources | P + R/P pour politiques/listes/règles |
| Sorts octroyés et caractéristique choisie : `CharacterFeatureSpellService`, `CharacterFeatureSpellAbilityChoice` | Non : INSERT/UPDATE DBAL, dont UPSERT du choix sans `setState` | P sur `character_feature_spell`, `character_spell_grant_ability_choice` ; R/P sur octrois |
| Grimoires/parchemins : `SpellbookLibrary`, `WizardSpellbookWriter`, `PhysicalSpellCopy` | Non garanti : `spellbook_entry`, objets et acquisitions modifiés séparément | P du détenteur/de la réserve de campagne ; ancien et nouveau détenteurs en transfert |
| Métamagies : `CharacterSpellMetamagic`, moteur de lancement | Consommation par cast couverte ; acquisition/options dérivées ne le sont pas toutes | P sur ressources/choix ; R/P sur capacités et métadonnées des sorts |
| Formes sauvages : `PublicWildShapeController`, `WildShapeSessionService` | Oui pour transformation/PV/temps de jeu via `setState`, pas pour catalogue et éligibilité | P + R/P sur bêtes, traits, classes/capacités |
| Référentiels partagés : contrôleurs de catalogue, `SpellPolicyAdministration`, règles de capacités/ressources/maîtrises | Non : les associations changent sans nécessairement toucher les personnages | R pour OFFICIAL/public, P pour CUSTOM/privé ; inclure tables de liaison |
| Session ouverte/fermée, campagne/configuration, propriétaire, visibilité et droits | Non universel : `GameSession` et `Campaign` sont distincts de l'état | P ; invalider anciens/nouveaux propriétaires lors d'un transfert, vérifier les droits en SQL |

### Écritures indirectes et temps

Présents : commandes d'import de sorts/classes/races/dons/maîtrises/bêtes/objets,
`InitializeSpellPolicies2014Command`, `ReconcileFixedSpellGrantCommand`,
`BackfillCharacterSpellbookCommand`. `CharacterFeatureSpellService` réconcilie
des acquisitions par DBAL ; `FeatureSpellGrantReconciler` exige une transaction.
`PhysicalSpellCopy` écrit directement `spellbook_entry` ; les acquisitions
effectuent notamment des UPDATE SQL groupés. Il faut couvrir les tables,
pas seulement ajouter des appels aux contrôleurs publics.

Temps constaté : l'aube est une action MJ explicite ; Wild Shape utilise des
minutes de jeu avancées par une mutation (`WildShapeRules2014`), pas une échéance
murale. Les effets examinés sont terminés explicitement ou au repos. Les dates de
création/retrait ne constituent pas un moteur d'expiration. Aucun besoin actuel
identifié de recalcul toutes les cinq secondes pour ces durées.

Risques distincts, non affirmés comme pratiques de production : SQL manuel,
TRUNCATE, restauration, déclencheurs désactivés, nouveau writer/table oubliés,
modification de fichiers de règles/assets à URL constante. Les déclencheurs
couvrent le DML ordinaire des tables déclarées, pas le contournement administratif.
Une future expiration murale demanderait une échéance `validUntil` prise en compte
par le client, ou une invalidation explicite à l'expiration.

## 3. Choix d'architecture et atomicité

| Approche | Appréciation |
| --- | --- |
| Révision actuelle seule / maximum de timestamps | Rejet : trous de couverture, suppressions, associations et granularité temporelle |
| Révision dédiée par personnage | Précise mais propagation complexe vers plusieurs sessions/personnages et références |
| Révisions par domaine (sorts, capacités, inventaire…) | Plus sélectif, trop de dépendances croisées pour ce premier lot |
| Un compteur global pour toute écriture | Très simple mais invalidations entre MJ privés et contention globale : non retenu |
| Compteur par propriétaire + références publiques | Recommandé : peu de compteurs à lire, couverture large et isolation des données privées |
| Hash du profil, `MAX(updated_at)` de tout le graphe, statistiques PostgreSQL | Rejet : calcul coûteux ou signal non fiable ; ne pas utiliser `txid_current` comme version métier |

Schéma envisagé : table DBAL `portal_freshness_scope` avec clé de portée explicite
(`owner:<id>` ou `public`), compteur BIGINT et incarnation. Pas besoin d'hydrater
une nouvelle entité métier. L'identité de session/du personnage entre dans la
version opaque ; deux portails ne partagent jamais leurs réponses.

Déclencheurs INSERT/UPDATE/DELETE : `counter = counter + 1` dans **la transaction
de l'écriture**, jamais après commit, jamais via une séquence globale dont l'ordre
d'allocation ne prouve pas l'ordre des commits. Rollback des données = rollback du
compteur. Un compteur peut avancer plusieurs fois pour une action : l'égalité,
pas le nombre d'incréments, est le contrat.

Manifeste obligatoire en 3B.2 : chaque table de la matrice doit avoir une règle de
portée et un test. Propriétaire dérivé de `character -> campaign`, de la campagne,
de la référence racine ou de l'objet possédé ; jamais de l'utilisateur HTTP supposé.
Traiter OLD et NEW lors d'un déplacement, retrait ou changement OFFICIAL/CUSTOM.
Les suppressions en cascade doivent être couvertes au niveau de leur racine avant
perte de la relation permettant de retrouver le propriétaire. Une portée inconnue
ne doit pas être silencieusement assimilée à « public ».

Préférer une incrémentation par portée et instruction pour les imports/groupes,
plutôt qu'une boucle par personnage. Le détail des déclencheurs et transition tables
reste à valider sur le schéma réel. Les compteurs deviennent des points de contention
par MJ : transactions courtes, ordre de verrouillage défini, tests avec écritures
croisées et imports. Ne pas réessayer une mutation externe non idempotente à
l'aveugle en cas de deadlock. Si cette couverture impose une refonte des writers,
arrêter pour validation plutôt qu'élargir silencieusement le lot.

## 4. Contrat de lecture et cohérence

Proposition additive : `GET /public/characters/{accessToken}/freshness`
(préfixe `/api` via Angular). Réponse 200 :

```json
{"version":"opaque-v1-…","stateRevision":42}
```

Version opaque calculée à partir des compteurs, du contexte et de la génération
de contrat ; les BIGINT ne passent pas par un nombre JavaScript. Ne retourner ni
token, ni identifiant d'autre propriétaire, ni détails de mutation. `Cache-Control:
private, no-store`. Pas de 304 initialement : un petit JSON suffit.

**Une requête SQL scalaire indexée** visée : recherche du token unique, jointures
vers session/personnage/campagne et deux lignes de compteurs. Aucun chargement du
JSON d'état, aucune hydratation de graphe, résolution de capacités, synchronisation,
construction de sorts ou écriture. Reproduire les conditions d'accès existantes
avec tests de parité ; une session fermée reste consultable selon le contrat actuel.
Token absent/révoqué ou participation retirée : même refus que la lecture publique.
La lecture de fraîcheur n'accorde aucun droit supplémentaire aux mutations.

Le profil complet et les lectures secondaires portent aussi `freshnessVersion`.
**Ne jamais leur coller la dernière version sondée après leur sérialisation.**
Pour les GET complets : transaction courte REPEATABLE READ, idéalement READ ONLY,
ouverte avant la première lecture d'accès/version et toute hydratation. Même
connexion et snapshot pour la version et toutes les dépendances ; EntityManager
sans objets préchargés hors snapshot. Pas de verrou de lecture sur le compteur.
Une mutation commitée pendant cette projection produira une autre version au
prochain sondage, sans étiqueter des données anciennes avec la nouvelle version.
Tester les éventuels chemins de consultation qui tenteraient un flush ; ne pas
les masquer par une transaction prétendument read-only.

Les réponses de mutation ne peuvent recevoir cette étiquette qu'avec la même
preuve de cohérence. Option simple initiale : garder leur adoption immédiate
actuelle, les considérer comme une invalidation locale, puis vérifier/recharger
sans acquitter une version globale à partir d'une réponse partielle. Ne pas modifier
les transactions métier existantes pour fabriquer une version de lecture.

## 5. Frontend, erreurs et choix de capacités

- Sondage visible toutes les 5 s, immédiat au retour ; un seul sondage en vol,
  pas d'empilement. Repos : conserver son polling indépendant de 5 s.
- Version observée et version **effectivement adoptée** séparées. Une différence
  arme un rafraîchissement complet unique ; les sondages intermédiaires sont
  regroupés. Acquitter seulement après adoption de la réponse portant sa version.
- Garder génération, révision locale, sauvegardes et protections contre réponse
  ancienne. Une réponse rejetée ne fait pas avancer la version adoptée. Les actions
  restent immédiates et une mutation n'est jamais annulée au profit d'une lecture.
- Erreur réseau/5xx ou profil complet échoué : garder données et version adoptée,
  invalidation en attente, retry borné avec backoff (pas de boucle immédiate).
  Reprise visible immédiate. 404/accès retiré : arrêter l'utilisation du portail,
  ne pas traiter le refus comme une égalité de version.
- Chaque lecture secondaire conserve sa propre version adoptée. Pour
  `/spells/ability-choices`, une version identique évite le GET même si le tableau
  Angular est nouveau ; une autre version exige une lecture lorsque Capacités
  est consulté. La réponse PUT n'acquitte que les données qu'elle couvre.
  Garder l'état du composant et les protections LOT3A3 ; sa recréation actuelle
  au changement d'onglet peut conserver une lecture initiale sans cache transversal.
- Ce compteur large supprime les appels sur profil inchangé, mais **pas** tous
  les appels après une mutation sans rapport (PV d'un autre joueur du même MJ,
  par exemple). Aucun découpage métier plus fin dans le premier lot.

Le PATCH générique non réaffectant `playerSpells` reste documenté par LOT3A3 :
aucune correction dans ce lot. Ne pas acquitter un profil entier sur la seule
base de cette réponse partiellement adoptée lors de l'intégration future.

### Repli et limites des garanties

Tant qu'une table/voie d'écriture reste non couverte, **conserver le chargement
complet visible toutes les 30 s**, en plus du sondage expérimental. Coût : encore
2 profils/minute/portail + 12 petites lectures/minute ; aucun gain de profils
revendiqué pendant cette phase. Une égalité de version n'est alors pas une preuve
suffisante pour désactiver les anciennes lectures secondaires.

Après couverture démontrée : proposer un contrôle complet de sécurité toutes les
5 minutes visibles (0,2 profil/minute), forcé indépendamment de l'égalité de version,
avec relecture des données secondaires consultées. Ce délai de repli dégradé est
à valider : il borne un oubli d'invalidation, il ne garantit pas cinq secondes
pour une écriture hors contrat. Sans accord sur cette borne, conserver 30 s.
Une panne réseau ne permet évidemment aucune borne de fraîcheur.

Restauration de base ou changement des règles en code : nouvelle incarnation/
génération avant remise en service, pour éviter la réutilisation d'une ancienne
version. Les fichiers de médias remplacés à URL identique demandent leur propre
stratégie de version d'URL ; un compteur de profil ne purge pas un cache d'image.

## 6. Périmètre proposé du lot 3B.2

1. Compléter le manifeste table → portée → mutation → test à partir de cette
   matrice, y compris tables DBAL sans entité, transferts et cascades. Toute lacune
   bloque le retrait du polling complet, pas la mise en place du repli.
2. Migration additive : table/initialisation des compteurs et déclencheurs,
   droits minimaux d'exécution ; aucune extension PostgreSQL. Prévoir activation
   réversible et génération de contrat. Pas de calcul ni fan-out métier dans les triggers.
3. Repository DBAL et service `PortalFreshnessReader`, endpoint public dédié ;
   wrapper de snapshot pour `CharacterSessionStateSerializer` et les GET de
   `PlayerSpellController` (gestion et ability-choices), sans changer leurs règles.
4. Contrats TypeScript `character-session-state-api.service.ts` et services sorts ;
   orchestration dans `player-portal.ts`, invalidation/version dans `CharacterFeatures`
   et `PlayerSpells`. Pas de révision par domaine, refonte du portail ou cache Redis.
5. Mode de transition avec repli, puis retrait du poll complet fréquent seulement
   après validation des tests de couverture, concurrence et coût d'écriture.

Tests indispensables, **à exécuter en 3B.2 seulement** :

- Chaque famille de la matrice change la version ; mêmes données sans écriture
  restent stables ; rollback ne change pas la version. Couvrir UPDATE DBAL,
  insertion/suppression d'association, import et opération groupée.
- Deux propriétaires, deux personnages et deux sessions ; référence publique,
  privée, changement de propriétaire/origine, transfert d'objet, suppression cascade.
- Deux connexions : commit avant/pendant/après sérialisation ; rollback, verrou
  concurrent, réponse arrivée en retard, absence de couple version/données hybride.
- Parité d'accès, retrait de participation, session fermée, droits modifiés.
- Mocks Angular : visibilité, 5 s/30 s de repli, repos indépendant, mutation en
  cours, plusieurs invalidations, erreurs puis reprise, choix mis à jour malgré
  capacités visuellement identiques ; aucun acquittement d'une réponse rejetée.
- Instantanés métier avant/après de profils et choix ; test des GET READ ONLY,
  compteur de résolutions nul sur l'endpoint léger.

Mesures ciblées futures : nombre SQL (cible 1 pour le sondage hors infrastructure),
absence de SQL de catalogue/écriture, appels resolver/directory/serializer = 0,
CPU PHP, durée SQL/HTTP et mémoire sur les états 27/34/35. Vérifier le plan indexé
sur token unique et clés de portée, taille constante de réponse, puis 1/5/10
portails locaux inactifs. Attendu hors repos : 12 sondages/minute/portail et aucun
profil complet hors invalidation/repli. Mesurer également contention/coût des
triggers sur une action et un petit lot d'import : aucun gain chiffré présumé.

Limite majeure assumée : l'architecture est simple à lire, mais la preuve de
couverture des écritures reste le travail principal de 3B.2. Ce rapport ne prétend
pas qu'une liste exhaustive de triggers ou leur coût aient déjà été validés.
