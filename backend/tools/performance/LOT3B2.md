# Lot 3B.2 — blocage initial et expérimentation des invalidations différées

**Mise à jour : étape expérimentale autorisée et réalisée.** L'implémentation
applicative reste non commencée. Les sections initiales ci-dessous décrivent
l'arrêt précédent ; les résultats nouveaux figurent à la fin du document.

Branche : `audit/performance`. **Lot non implémenté.** Ce document consigne un
risque de verrouillage identifié pendant l'examen préalable demandé, avant toute
migration ou modification applicative. `LOT3B1.md`, déjà non suivi au début de
l'intervention, est conservé sans modification.

## Architecture demandée et premiers constats

Architecture retenue pour la suite : compteurs personnage, propriétaire et
références publiques, identité personnage/session, incarnation et génération de
contrat. La révision ORM existante reste indépendante.

Les mutations simples de `CharacterSessionState` peuvent être rattachées au
personnage, sans incrément automatique du propriétaire. Il ne faut cependant pas
classer toute une action multi-cibles d'après sa seule première écriture :

- `CharacterSpellHitPointEffects::lockCharacters` verrouille les personnages
  concernés dans l'ordre de leurs identifiants (`:23–28`).
- `prepare()` charge et verrouille les états des cibles (`:64` et suivantes).
- `CharacterHitPointBoostService` écrit chaque état ciblé (`:45`) et crée/modifie
  les effets correspondants (`:55–60`). La consommation du lanceur est distincte.
- `CharacterInspirationService::changeLocked` touche les états des différentes
  sessions du même personnage. Un compteur personnage suffit pour cette propagation.
- Les infusions restent un cas large : créateur, destinataire et objet peuvent
  être distincts (`ItemInfusions::finishPreparation`, `apply`, `remove`).

Ces constats ne constituent pas encore une preuve exhaustive d'isolation de
toutes les données du JSON d'état, ni un manifeste complet table → portée → test.
Le compteur personnage n'impose pas, à lui seul, une refonte du modèle métier.
Le blocage concerne l'ordre d'acquisition des verrous des compteurs partagés.

## Risque concret ajouté par des déclencheurs immédiats

Deux chemins existants sur les octrois d'une capacité privée acquièrent les
verrous dans des ordres différents :

| Chemin | Ordre présent dans le code |
| --- | --- |
| `FeatureSpellGrantController::create` | INSERT de `feature_spell_grant` à la ligne 105, puis `reconcile()` à la ligne 111 |
| `FeatureSpellGrantController::update` | `prepare()` des bénéficiaires à la ligne 125, puis UPDATE de `feature_spell_grant` à la ligne 171 |
| `FeatureSpellGrantReconciler` | `prepare()` verrouille les personnages par `FOR UPDATE` à la ligne 33 ; `reconcile()` l'appelle si les candidats ne sont pas déjà fournis, ligne 42 |

Avec un déclencheur immédiat qui incrémente le compteur du propriétaire P sur
chaque écriture de son octroi privé, l'entrelacement suivant devient possible :

1. T1 crée un octroi : INSERT, puis verrou du compteur P par le déclencheur.
2. T2 modifie un autre octroi de la même capacité : `prepare()` verrouille un
   personnage bénéficiaire A, puis son UPDATE attend le compteur P détenu par T1.
3. T1 lance sa réconciliation et attend A, détenu par T2.

Cycle : **T1 détient P et attend A ; T2 détient A et attend P.**
PostgreSQL devrait interrompre une transaction, introduisant un échec métier
supplémentaire. Trier seulement les identifiants des compteurs ne supprime pas
ce cycle entre compteur et ligne métier.

Il s'agit d'un scénario déduit des chemins et verrous présents, **pas d'un deadlock
reproduit expérimentalement**. Aucun déclencheur n'a été installé pour le provoquer.
Le problème subsiste avec l'architecture hybride : les références privées
partagées doivent toujours invalider le propriétaire.

## Choix nécessaire avant implémentation

Deux pistes demandent un examen supplémentaire :

1. **Uniformiser l'ordre des writers concernés**, avant leurs premières écritures.
   Déplacer le verrouillage des bénéficiaires avant l'INSERT corrigerait ce cas,
   mais ne prouverait pas la sûreté des autres writers ORM/DBAL et traitements
   groupés. Cela touche les transactions métier pour introduire la fraîcheur,
   ce que les consignes demandent précisément d'éviter.
2. **Regrouper les invalidations puis incrémenter les compteurs en fin de
   transaction**, au moyen de déclencheurs différés. Piste recommandée à étudier
   pour préserver les writers : capturer les anciennes/nouvelles portées au moment
   du DML, collecter les portées de la transaction, puis les traiter une fois dans
   un ordre déterministe avant commit. Un simple trigger différé par ligne ne
   suffit pas à garantir cet ordre. Il faut aussi vérifier cascades, contraintes
   différées, savepoints et l'éventuelle utilisation de `SET CONSTRAINTS`.

La seconde piste reste transactionnelle et compatible en principe avec une
lecture MVCC des compteurs, mais ajoute un mécanisme de collecte/vidage absent de
LOT3B1. Sa sûreté et son coût ne sont pas démontrés ici. Ne pas contourner ce point
par un compteur non transactionnel, un verrou global de toutes les actions ou une
relance aveugle des mutations.

**Proposition de reprise à valider :** isoler d'abord une preuve de fonctionnement
des invalidations différées dans une base de test, reproduisant les deux writers
ci-dessus, deux actions individuelles de personnages distincts, une opération
multi-cibles, rollback et savepoint. Décider ensuite si cette mécanique reste
assez simple pour poursuivre le manifeste et l'intégration du lot 3B.2.

## État des livrables et validations

- Manifeste exhaustif, compteurs, migration, endpoint et intégration Angular :
  **non réalisés** ; aucun mécanisme partiellement opérationnel laissé en place.
- Tests backend/Angular, build, mesures de triggers, endpoint 27/34/35 et simulation
  de combat : **non exécutés**, puisque l'implémentation est arrêtée avant migration.
- Aucune base de données modifiée ; aucune connexion à la production.
- Seul fichier créé par cette intervention : ce rapport. Aucun commit/push.
- Mode actif inchangé : profil complet visible à 30 secondes, décisions de repos
  indépendantes à 5 secondes et optimisations 3A existantes. Aucun sondage léger
  ni mode de secours à 5 minutes activé ; aucune procédure de retour arrière
  applicative nécessaire pour cette intervention.

Le PATCH générique n'est pas modifié. Le travail attend une décision sur le
mécanisme de verrouillage avant reprise de l'implémentation.

## Expérimentation autorisée — résultats

### Périmètre et protocole

Exécution exclusivement dans Docker local, base neuve dédiée
`freshness_probe_20261129`, sans copie des données applicatives. Tables synthétiques
et script jetables, connexions PDO indépendantes et processus PHP enfants ;
Doctrine du conteneur utilisé pour les contrôles ORM et DBAL. Aucun endpoint,
Angular, migration définitive ou transaction métier modifié. L'inventaire du
schéma applicatif local a seulement lu les catalogues PostgreSQL.

Le scénario de verrous reproduit **l'ordre des opérations identifié**, sur des
lignes synthétiques : ce n'est pas un test HTTP des contrôleurs réels. Barrières
entre processus pour imposer l'entrelacement, timeouts SQL de 8 s/verrous de 6 s.
Les erreurs de deadlock observées sont `40P01`, pas des dépassements de timeout.

Prototype :

- `counters(scope PRIMARY KEY, version BIGINT)` : portées personnage, propriétaire,
  public précréées. Elles sont explicites dans les données synthétiques ; la
  résolution réelle des portées par relations n'est pas encore testée.
- `queue(tx, scope, PRIMARY KEY(tx, scope))` : collecte transactionnelle persistante,
  séparée par identifiant de transaction ; pas de file asynchrone après commit.
- Trigger AFTER ROW de collecte : INSERT des portées OLD/NEW avec
  `ON CONFLICT DO NOTHING`. Aucun compteur verrouillé pendant cette collecte.
- Constraint trigger sur INSERT de queue, `DEFERRABLE INITIALLY DEFERRED` : lit
  toutes les portées de la transaction, tri `COLLATE "C"`, incrémente chaque
  compteur, puis supprime la collecte. Les autres événements différés déjà
  programmés trouvent une file vide. Compteur absent : exception et rollback.
- Une table de trace jetable enregistre l'ordre des incréments pour les assertions.
  Elle n'est pas une composante recommandée pour la production.

Le prototype utilise `txid_current()` pour **identifier la collecte**, jamais
comme version de fraîcheur ou ordre de commit. La version reste un compteur
transactionnel. Les lectures concurrentes voient l'ancienne paire données/compteurs
avant commit et la nouvelle après commit, sans acquitter un état intermédiaire.

### Résultats fonctionnels et concurrence

| Expérience | Résultat observé |
| --- | --- |
| Scénario initial, triggers immédiats | Deadlock reproduit : une transaction annulée avec `40P01` |
| Même entrelacement, collecte différée | Les deux transactions commitent |
| Deux UPDATE du même personnage dans une transaction | Un seul incrément personnage ; aucun incrément de l'autre personnage ou du propriétaire |
| Deux personnages, première transaction maintenue ouverte | Le second processus commite avant la fin du premier ; premier compteur encore invisible depuis une autre connexion |
| Deux transactions avec portée propriétaire commune et lignes distinctes | Les deux commitent ; compteur commun augmente de 2, aucune invalidation perdue ; transactions synchronisées avant commit |
| Une transaction touchant les propriétaires 2 puis 1 | Trace d'acquisition : propriétaire 1 puis 2 |
| Modification individuelle de deux cibles dans une transaction | Les deux compteurs personnage augmentent, pas celui du propriétaire |
| Portée publique | Seul le compteur public augmente |
| INSERT, transfert entre propriétaires, DELETE dans une transaction | Ancienne et nouvelle portées incrémentées une fois chacune |
| DELETE parent avec enfant en cascade | Portées du parent et de l'enfant conservées par OLD et incrémentées |
| Rollback total | Compteurs inchangés, collecte annulée |
| Savepoint annulé | Portée écrite avant savepoint conservée ; portée uniquement écrite après savepoint non invalidée |
| Savepoint libéré puis commit | Invalidation persistée |
| UPDATE DBAL / flush ORM d'une entité prototype | Invalidation constatée pour les deux chemins |
| Portée inconnue découverte au commit, après un incrément déjà effectué | Commit refusé ; données métier et compteurs reviennent tous à leur valeur initiale |
| Fin normale de transaction | File de collecte vide |

Il ne s'agit pas d'une preuve universelle d'absence de deadlock. Les tests couvrent
des entrelacements déterminés, pas tous les writers, niveaux d'isolation ou
contraintes du projet. Les compteurs partagés restent sérialisés au commit ; ils
ne suppriment pas la contention, ils en déplacent l'acquisition après les verrous
métier **dans le cas où aucune écriture métier ne suit le vidage**.

### Deux limites démontrées, à ne pas masquer

**1. `SET CONSTRAINTS ALL IMMEDIATE`.** Le vidage intervient avant la fin des
écritures. Deux UPDATE d'une portée ont produit 3 incréments dans le prototype
(collecte OLD et NEW séparée lors du second UPDATE en mode immédiat). Plus grave :
en ajoutant ce SET après la première écriture du scénario initial, le deadlock
`40P01` a été reproduit avec les triggers pourtant déclarés différés.

**2. Autre trigger différé produisant une écriture métier après le premier vidage.**
Une seconde instruction sur une table auxiliaire a programmé une écriture différée
vers un personnage. Au commit, la trace était `owner:2`, puis `character:1` :
l'invalidation n'est pas perdue, mais l'ordre global trié est cassé entre les deux
vidages. Un premier essai avec deux triggers sur la même instruction passait
parce que les événements étaient exécutés dans un autre ordre ; ce succès ne
constituait donc pas une garantie. Le scénario en deux instructions expose la limite.

Un constraint trigger n'est **pas** un hook universel « après toutes les écritures,
juste avant commit ». Une garde signalant une collecte après vidage serait utile
pour échouer explicitement, mais ne prouverait pas l'absence de deadlock : une
écriture tardive peut attendre un verrou métier avant même d'atteindre la collecte.

Inventaire local actuel : aucune contrainte déclarée DEFERRABLE dans le schéma
public ; trois triggers utilisateur, tous immédiats :
`clear_ended_infusion_attunement`, `retire_infusions_after_choice_update`,
`retire_infusions_before_item_delete`. Aucun `SET CONSTRAINTS` trouvé dans les
sources applicatives/migrations inspectées. Des outils de tests créent des
constraint triggers différés de rejet au commit : ils devront rester couverts,
notamment pour vérifier le rollback, et ne sont pas des writers métier de production.
Cet inventaire local ne prouve pas l'identité du schéma de production.

### Coût ciblé, sans benchmark de profil

20 transactions mesurées après 1 échauffement par cas ; chaque transaction UPDATE
1 ou 1 000 lignes synthétiques partageant une portée. Mesure murale PHP incluant
BEGIN, UPDATE, COMMIT et les échanges avec PostgreSQL Docker. Médiane = moyenne
des valeurs centrales ; p95 = rang `ceil(0,95 × 20)` ; maximum également conservé.
Baseline = trigger de collecte désactivé sur la seule table prototype. Pas de
mesure CPU PostgreSQL, WAL, vacuum ou test de charge prolongé.

| Collecte | Lignes/transaction | Médiane ms | p95 ms | Maximum ms |
| --- | ---: | ---: | ---: | ---: |
| Désactivée | 1 | 25,03 | 33,65 | 41,84 |
| Différée | 1 | 28,93 | 36,43 | 77,06 |
| Désactivée | 1 000 | 36,17 | 53,32 | 89,64 |
| Différée | 1 000 | 115,02 | 163,42 | 226,45 |

Dans chaque cas activé : 21 incréments, échauffement compris, et non 21 000 pour
le lot de 1 000 lignes. Le regroupement des **compteurs** fonctionne, mais le coût
de collecte reste proportionnel aux lignes et aux tentatives d'INSERT OLD/NEW.
Le prototype row-level n'est donc pas à généraliser tel quel aux imports lourds.
Ces petites séries locales, successives et bruitées ne prédisent pas Alwaysdata.
Le processus indépendant a terminé en environ 119 ms pendant que l'autre
transaction restait ouverte ; ce temps inclut son démarrage PHP et n'est pas
une mesure de coût de verrou pur.

Pour la suite : collecte groupée par instruction/portées distinctes sur les gros
writers, si les transition tables et cascades le permettent. Cette variante
n'a pas été implémentée ni mesurée ici. Prévoir WAL et maintenance de la table
de collecte : les lignes sont supprimées au commit, mais le churn existe.

### Permissions PostgreSQL

Un rôle local jetable NOLOGIN, NOSUPERUSER, NOCREATEDB, NOCREATEROLE a pu créer une
fonction PL/pgSQL et un constraint trigger avec les droits de schéma/table adaptés,
puis effectuer le DML et les incréments. Aucune extension ni SECURITY DEFINER
n'a été nécessaire au prototype.

Limite effectivement rencontrée : le même rôle, disposant de TRIGGER mais pas
propriétaire de la table, n'a pas pu supprimer le trigger (`42501`, « must be owner
of relation records »). La migration réversible exige donc des droits de propriétaire
sur les tables concernées, pas seulement le droit de création de trigger.
Le nettoyage de cet objet de test est passé par le propriétaire local.

En production, vérifier **avant toute migration** : propriété des tables, CREATE
sur le schéma choisi, USAGE du langage, droits d'exécution et DML sur collecte/
compteurs. SECURITY INVOKER suppose ces droits pour chaque rôle d'écriture.
Si des rôles restreints doivent écrire sans accéder directement aux compteurs,
une solution SECURITY DEFINER demanderait une étude séparée (search_path fixé,
objets qualifiés, droits minimaux). Les permissions effectives Alwaysdata n'ont
pas été interrogées ; compatibilité fonctionnelle PostgreSQL démontrée localement,
compatibilité du compte de production encore à vérifier.

### Recommandation et décision restante

**Retenir conditionnellement la collecte transactionnelle différée, pas la
déclarer prête à intégrer.** Elle résout expérimentalement le cycle identifié
sans modifier l'ordre des transactions métier, avec atomicité et regroupement.
Le contrat nécessaire est explicite :

1. Pas de vidage anticipé des contraintes dans les writers couverts.
2. Pas de writer différé exécuté après la collecte ; inventaire du schéma et test
   de non-régression lors de l'ajout d'un trigger/contrainte.
3. Toutes les portées capturées au DML, y compris OLD lors des cascades ; portées
   inconnues rejetées, sans fallback silencieux vers le public.
4. Acquisition de tous les compteurs de la collecte dans un ordre total stable ;
   aucune lecture/verrou métier supplémentaire dans la fonction de vidage.
5. Tests sur les vraies relations et rôles avant généralisation ; coûts d'import
   à réduire/valider séparément, sans promesse de gain global.

Si le contrat doit inclure des writers arbitraires utilisant SET CONSTRAINTS ou
des écritures métier différées, ce prototype **ne satisfait pas** l'exigence
d'absence de nouveaux cycles. Ne pas le déployer en prétendant le contraire.
La validation suivante doit accepter ce périmètre supporté ou demander une autre
architecture. La matrice exhaustive du projet, les contrôleurs réels, la migration,
les snapshots de lecture, l'endpoint et Angular restent hors de cette étape.

Aucun benchmark complet, commit, push ou déploiement. Polling actif inchangé.
Nettoyage effectué : base isolée et rôle jetable supprimés avec succès, script
prototype et fichiers de synchronisation retirés. Seul ce rapport est modifié
par cette étape ; `LOT3B1.md` reste inchangé.
La reprise applicative du lot 3B.2 attend une nouvelle validation explicite.
