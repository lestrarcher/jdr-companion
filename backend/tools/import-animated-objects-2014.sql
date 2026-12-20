-- JdR Companion – Animation d'objets / Serviteur miniature, règles 2014.
-- Prérequis : patch jdr-invocations-animated-objects.patch déployé (moteur de budget).
-- Données numériques : Basic Rules 2014 et Xanathar's Guide to Everything.
-- https://www.dndbeyond.com/spells/1997-animate-objects
-- https://www.aidedd.org/dnd/monstres.php?vo=tiny-servant
-- Aucun sort existant configuré, profil préexistant ou personnage n'est écrasé.
-- Simulation par défaut ; psql -v apply=1 après lecture de l'aperçu.
\set ON_ERROR_STOP on
\encoding UTF8
\if :{?apply}
\else
\set apply false
\endif
BEGIN;
\if :apply
SET LOCAL lock_timeout='5s';
LOCK TABLE spell_definition, beast, beast_natural_weapon,
 character_feature_definition, beast_feature IN SHARE ROW EXCLUSIVE MODE;
\endif

CREATE TEMP TABLE object_seed ON COMMIT DROP AS
SELECT * FROM jsonb_to_recordset($data$
[
  {"family":"animate-objects","slug":"animated-object-2014-tiny","name":"Objet animé — Très petit","source_url":"https://www.aidedd.org/dnd/sorts.php?vf=animation-d-objets","stat_block":{"size":"Tiny","armorClass":18,"hitPoints":20,"hitDice":null,"abilities":{"str":4,"dex":18,"con":10,"int":3,"wis":3,"cha":1},"speed":{"walk":9},"senses":{"blindsight":9},"languages":[],"damageResistances":[],"damageImmunities":[],"conditionImmunities":[],"actions":[],"traits":[]},"attack":{"sourceKey":"animated-object-2014-attack","name":"Coup","attackType":"melee","attackBonus":8,"damageComponents":[{"dice":"1d4+4","type":"bludgeoning"}],"description":"Allonge : 1,50 m. Le MJ peut adapter le type de dégâts à la forme de l’objet.","sourceHash":"3b00f0cf5f19d986670f7feb6803a75011f490f1da8f92e43d503d5141f52d9d"},"traits":[{"slug":"animated-object-2014-tiny-movement","name":"Déplacement selon la forme","description":"Marche de 9 m si doté de membres locomoteurs ; sinon vol stationnaire de 9 m. Vitesse nulle si fixé à un support."},{"slug":"animated-object-2014-tiny-sens","name":"Perception","description":"Aveugle au-delà de sa vision aveugle."},{"slug":"animated-object-2014-tiny-command","name":"Ordres","description":"Le lanceur donne des ordres par action bonus, à 150 m maximum."},{"slug":"animated-object-2014-tiny-revert","name":"Retour à l’état d’objet","description":"À 0 PV, reprend sa forme initiale ; les dégâts excédentaires sont appliqués à l’objet."}]},
  {"family":"animate-objects","slug":"animated-object-2014-small","name":"Objet animé — Petit","source_url":"https://www.aidedd.org/dnd/sorts.php?vf=animation-d-objets","stat_block":{"size":"Small","armorClass":16,"hitPoints":25,"hitDice":null,"abilities":{"str":6,"dex":14,"con":10,"int":3,"wis":3,"cha":1},"speed":{"walk":9},"senses":{"blindsight":9},"languages":[],"damageResistances":[],"damageImmunities":[],"conditionImmunities":[],"actions":[],"traits":[]},"attack":{"sourceKey":"animated-object-2014-attack","name":"Coup","attackType":"melee","attackBonus":6,"damageComponents":[{"dice":"1d8+2","type":"bludgeoning"}],"description":"Allonge : 1,50 m. Le MJ peut adapter le type de dégâts à la forme de l’objet.","sourceHash":"bcc18850e88bd22f6015ef6a8b5dabb575df519a97c447c159152a11e5715b88"},"traits":[{"slug":"animated-object-2014-small-movement","name":"Déplacement selon la forme","description":"Marche de 9 m si doté de membres locomoteurs ; sinon vol stationnaire de 9 m. Vitesse nulle si fixé à un support."},{"slug":"animated-object-2014-small-sens","name":"Perception","description":"Aveugle au-delà de sa vision aveugle."},{"slug":"animated-object-2014-small-command","name":"Ordres","description":"Le lanceur donne des ordres par action bonus, à 150 m maximum."},{"slug":"animated-object-2014-small-revert","name":"Retour à l’état d’objet","description":"À 0 PV, reprend sa forme initiale ; les dégâts excédentaires sont appliqués à l’objet."}]},
  {"family":"animate-objects","slug":"animated-object-2014-medium","name":"Objet animé — Moyen","source_url":"https://www.aidedd.org/dnd/sorts.php?vf=animation-d-objets","stat_block":{"size":"Medium","armorClass":13,"hitPoints":40,"hitDice":null,"abilities":{"str":10,"dex":12,"con":10,"int":3,"wis":3,"cha":1},"speed":{"walk":9},"senses":{"blindsight":9},"languages":[],"damageResistances":[],"damageImmunities":[],"conditionImmunities":[],"actions":[],"traits":[]},"attack":{"sourceKey":"animated-object-2014-attack","name":"Coup","attackType":"melee","attackBonus":5,"damageComponents":[{"dice":"2d6+1","type":"bludgeoning"}],"description":"Allonge : 1,50 m. Le MJ peut adapter le type de dégâts à la forme de l’objet.","sourceHash":"25dad43fc9d8a592d3bbe803153eca0a8571a19f93e837583733b1f15bd146ed"},"traits":[{"slug":"animated-object-2014-medium-movement","name":"Déplacement selon la forme","description":"Marche de 9 m si doté de membres locomoteurs ; sinon vol stationnaire de 9 m. Vitesse nulle si fixé à un support."},{"slug":"animated-object-2014-medium-sens","name":"Perception","description":"Aveugle au-delà de sa vision aveugle."},{"slug":"animated-object-2014-medium-command","name":"Ordres","description":"Le lanceur donne des ordres par action bonus, à 150 m maximum."},{"slug":"animated-object-2014-medium-revert","name":"Retour à l’état d’objet","description":"À 0 PV, reprend sa forme initiale ; les dégâts excédentaires sont appliqués à l’objet."}]},
  {"family":"animate-objects","slug":"animated-object-2014-large","name":"Objet animé — Grand","source_url":"https://www.aidedd.org/dnd/sorts.php?vf=animation-d-objets","stat_block":{"size":"Large","armorClass":10,"hitPoints":50,"hitDice":null,"abilities":{"str":14,"dex":10,"con":10,"int":3,"wis":3,"cha":1},"speed":{"walk":9},"senses":{"blindsight":9},"languages":[],"damageResistances":[],"damageImmunities":[],"conditionImmunities":[],"actions":[],"traits":[]},"attack":{"sourceKey":"animated-object-2014-attack","name":"Coup","attackType":"melee","attackBonus":6,"damageComponents":[{"dice":"2d10+2","type":"bludgeoning"}],"description":"Allonge : 1,50 m. Le MJ peut adapter le type de dégâts à la forme de l’objet.","sourceHash":"a9d507539442270f4233e7a7576037156ec04cbee27aad5d558d8a3f6744c40c"},"traits":[{"slug":"animated-object-2014-large-movement","name":"Déplacement selon la forme","description":"Marche de 9 m si doté de membres locomoteurs ; sinon vol stationnaire de 9 m. Vitesse nulle si fixé à un support."},{"slug":"animated-object-2014-large-sens","name":"Perception","description":"Aveugle au-delà de sa vision aveugle."},{"slug":"animated-object-2014-large-command","name":"Ordres","description":"Le lanceur donne des ordres par action bonus, à 150 m maximum."},{"slug":"animated-object-2014-large-revert","name":"Retour à l’état d’objet","description":"À 0 PV, reprend sa forme initiale ; les dégâts excédentaires sont appliqués à l’objet."}]},
  {"family":"animate-objects","slug":"animated-object-2014-huge","name":"Objet animé — Très grand","source_url":"https://www.aidedd.org/dnd/sorts.php?vf=animation-d-objets","stat_block":{"size":"Huge","armorClass":10,"hitPoints":80,"hitDice":null,"abilities":{"str":18,"dex":6,"con":10,"int":3,"wis":3,"cha":1},"speed":{"walk":9},"senses":{"blindsight":9},"languages":[],"damageResistances":[],"damageImmunities":[],"conditionImmunities":[],"actions":[],"traits":[]},"attack":{"sourceKey":"animated-object-2014-attack","name":"Coup","attackType":"melee","attackBonus":8,"damageComponents":[{"dice":"2d12+4","type":"bludgeoning"}],"description":"Allonge : 1,50 m. Le MJ peut adapter le type de dégâts à la forme de l’objet.","sourceHash":"0dc89be2ff0ec54ad24026a25124a40e2e6055e797a8a5fb9c41cf9e5849135b"},"traits":[{"slug":"animated-object-2014-huge-movement","name":"Déplacement selon la forme","description":"Marche de 9 m si doté de membres locomoteurs ; sinon vol stationnaire de 9 m. Vitesse nulle si fixé à un support."},{"slug":"animated-object-2014-huge-sens","name":"Perception","description":"Aveugle au-delà de sa vision aveugle."},{"slug":"animated-object-2014-huge-command","name":"Ordres","description":"Le lanceur donne des ordres par action bonus, à 150 m maximum."},{"slug":"animated-object-2014-huge-revert","name":"Retour à l’état d’objet","description":"À 0 PV, reprend sa forme initiale ; les dégâts excédentaires sont appliqués à l’objet."}]},
  {"family":"tiny-servant","slug":"tiny-servant-2014","name":"Serviteur miniature","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=tiny-servant","stat_block":{"size":"Tiny","armorClass":15,"hitPoints":10,"hitDice":"4d4","abilities":{"str":4,"dex":16,"con":10,"int":2,"wis":10,"cha":1},"speed":{"walk":9,"climb":9},"senses":{"blindsight":18,"passive_perception":10},"languages":[],"damageResistances":[],"damageImmunities":["poison","psychic"],"conditionImmunities":["blinded","charmed","deafened","exhaustion","frightened","paralyzed","petrified","poisoned"],"actions":[],"traits":[]},"attack":{"sourceKey":"animated-object-2014-attack","name":"Coup","attackType":"melee","attackBonus":5,"damageComponents":[{"dice":"1d4+3","type":"bludgeoning"}],"description":"Allonge : 1,50 m.","sourceHash":"94792b7cca8b2c6b4c09181d293b1b233e4be602468bc785f42bbc25a43f7edb"},"traits":[{"slug":"tiny-servant-2014-sens","name":"Perception","description":"Aveugle au-delà de sa vision aveugle."},{"slug":"tiny-servant-2014-command","name":"Ordres","description":"Le lanceur donne des ordres par action bonus, à 36 m maximum."},{"slug":"tiny-servant-2014-revert","name":"Retour à l’état d’objet","description":"À 0 PV, reprend sa forme initiale ; les dégâts excédentaires sont appliqués à l’objet."}]}
]
$data$::jsonb) AS p(family text,slug text,name text,source_url text,stat_block jsonb,attack jsonb,traits jsonb);

CREATE TEMP VIEW object_traits AS
SELECT p.slug,(t.ord-1)::int AS position,t.data
FROM object_seed p CROSS JOIN LATERAL jsonb_array_elements(p.traits) WITH ORDINALITY AS t(data,ord);

CREATE TEMP TABLE object_profile_plan ON COMMIT DROP AS
SELECT p.slug,p.name,p.family,
 CASE
  WHEN EXISTS (SELECT 1 FROM beast x WHERE lower(x.name)=lower(p.name) AND x.slug<>p.slug)
       THEN 'CONFLIT NOM : PRÉSERVÉ'
  WHEN b.id IS NULL THEN 'À CRÉER'
  WHEN b.origin='OFFICIAL' AND b.owner_id IS NULL
    AND b.creature_type='construct' AND b.challenge_rating IS NULL
    AND b.familiar_eligibility='none' AND b.spirit_scaling IS NULL
    AND b.creature_subtypes::jsonb='[]'::jsonb AND b.stat_block::jsonb=p.stat_block
    AND (SELECT count(*) FROM beast_natural_weapon w WHERE w.beast_id=b.id)=1
    AND EXISTS (SELECT 1 FROM beast_natural_weapon w WHERE w.beast_id=b.id
     AND w.source_key=p.attack->>'sourceKey' AND w.name=p.attack->>'name'
     AND w.attack_type=p.attack->>'attackType' AND w.attack_bonus=(p.attack->>'attackBonus')::int
     AND w.damage_components::jsonb=p.attack->'damageComponents' AND w.description=p.attack->>'description')
    AND (SELECT count(*) FROM beast_feature bf WHERE bf.beast_id=b.id)=jsonb_array_length(p.traits)
    AND NOT EXISTS (SELECT 1 FROM object_traits t WHERE t.slug=p.slug AND NOT EXISTS (
      SELECT 1 FROM beast_feature bf JOIN character_feature_definition cf ON cf.id=bf.feature_definition_id
      WHERE bf.beast_id=b.id AND cf.slug=t.data->>'slug' AND cf.name=t.data->>'name'
       AND cf.description=t.data->>'description' AND cf.visible IS TRUE
       AND cf.origin='OFFICIAL' AND cf.owner_id IS NULL AND bf.display_order=t.position))
       THEN 'DÉJÀ OK'
  ELSE 'FICHE EXISTANTE : PRÉSERVÉE'
 END AS operation
FROM object_seed p LEFT JOIN beast b ON b.slug=p.slug;

CREATE TEMP TABLE object_new ON COMMIT DROP AS
SELECT p.* FROM object_seed p JOIN object_profile_plan q USING(slug) WHERE q.operation='À CRÉER';

CREATE TEMP TABLE object_family ON COMMIT DROP AS
SELECT * FROM (VALUES
 ('animate-objects',5,true,1,'end','Objets animés',10,'budget',5,
  ARRAY['animation d''objets','animate objects'],ARRAY['https://www.aidedd.org/dnd/sorts.php?vf=animation-d-objets']),
 ('tiny-servant',3,false,480,'none','Serviteurs miniatures',1,'up-to',1,
  ARRAY['serviteur miniature','serviteur minuscule','tiny servant'],ARRAY['https://www.aidedd.org/dnd/sorts.php?vo=tiny-servant','https://www.aidedd.org/dnd/sorts.php?vf=serviteur-miniature'])
) AS f(slug,base_level,concentration,duration,concentration_end,label,quantity,quantity_mode,expected_count,names,urls);

CREATE TEMP TABLE object_rules ON COMMIT DROP AS
SELECT f.slug,f.base_level,f.concentration,f.names,f.urls,
 jsonb_build_object(
   'kind','summon','selectionMode','player','durationMinutes',f.duration,
   'concentrationEnd',f.concentration_end,'zeroHp','end','quantityTiers','[]'::jsonb,
   'options',jsonb_build_array(jsonb_build_object(
      'key','objects','label',f.label,'quantity',f.quantity,
      'quantityMode',f.quantity_mode,'quantityPerLevel',2,
      'maximumChallengeRating',NULL,'challengeRatingPerLevel',0,
      'creatureTypes','["construct"]'::jsonb,'requiredSubtypes','[]'::jsonb,
      'referenceSlugs',jsonb_agg(p.slug ORDER BY p.slug)) ||
      CASE WHEN f.quantity_mode='budget'
           THEN '{"sizeCosts":{"Tiny":1,"Small":1,"Medium":2,"Large":4,"Huge":8}}'::jsonb
           ELSE '{}'::jsonb END)) AS wanted_rule,
 bool_and(q.operation IN ('À CRÉER','DÉJÀ OK')) AS profiles_ready
FROM object_family f JOIN object_seed p ON p.family=f.slug
JOIN object_profile_plan q ON q.slug=p.slug
GROUP BY f.slug,f.base_level,f.concentration,f.names,f.urls,f.duration,f.concentration_end,f.label,f.quantity,f.quantity_mode;

CREATE TEMP TABLE object_spell_matches ON COMMIT DROP AS
SELECT r.slug AS family,count(s.id)::int AS matches,min(s.id) AS spell_id
FROM object_rules r LEFT JOIN spell_definition s
 ON s.edition='2014' AND s.origin='OFFICIAL' AND s.owner_id IS NULL
 AND (s.slug=r.slug OR replace(lower(s.name),chr(8217),chr(39))=ANY(r.names) OR s.source_url=ANY(r.urls))
GROUP BY r.slug;

CREATE TEMP TABLE object_rule_plan ON COMMIT DROP AS
SELECT r.slug,s.slug AS matched_slug,s.name AS matched_name,s.id AS spell_id,r.wanted_rule,
 CASE
  WHEN m.matches=0 THEN 'SORT ABSENT : NON ACTIVÉ'
  WHEN m.matches>1 THEN 'CORRESPONDANCE AMBIGUË : NON ACTIVÉ'
  WHEN s.level<>r.base_level OR s.concentration IS DISTINCT FROM r.concentration THEN 'SORT INCOMPATIBLE : PRÉSERVÉ'
  WHEN s.invocation_rule::jsonb=r.wanted_rule THEN 'DÉJÀ CONFIGURÉ'
  WHEN s.invocation_rule IS NOT NULL THEN 'RÈGLE EXISTANTE : PRÉSERVÉE'
  WHEN NOT r.profiles_ready THEN 'PROFILS INCOMPATIBLES : NON ACTIVÉ'
  ELSE 'À CONFIGURER'
 END AS operation
FROM object_rules r JOIN object_spell_matches m ON m.family=r.slug
LEFT JOIN spell_definition s ON m.matches=1 AND s.id=m.spell_id;

\echo === Profils des objets ===
SELECT p.name,p.stat_block->>'size' AS taille,p.stat_block->>'armorClass' AS ca,
 p.stat_block->>'hitPoints' AS pv,p.attack->>'attackBonus' AS attaque,q.operation
FROM object_seed p JOIN object_profile_plan q ON q.slug=p.slug
ORDER BY p.family, (p.stat_block->>'hitPoints')::int;

\echo === Configuration des deux sorts ===
SELECT slug,matched_slug,matched_name,operation FROM object_rule_plan ORDER BY slug;

DO $check$
BEGIN
 IF (SELECT count(*) FROM object_seed)<>6 OR (SELECT count(*) FROM object_family)<>2
 OR EXISTS (SELECT 1 FROM object_seed GROUP BY slug HAVING count(*)>1 OR slug IS NULL)
 OR EXISTS (SELECT 1 FROM object_family f WHERE f.expected_count<>(SELECT count(*) FROM object_seed p WHERE p.family=f.slug))
 OR EXISTS (SELECT 1 FROM object_seed p LEFT JOIN object_family f ON f.slug=p.family WHERE f.slug IS NULL)
 THEN RAISE EXCEPTION 'Inventaire incohérent.'; END IF;
 IF EXISTS (SELECT 1 FROM object_traits GROUP BY data->>'slug' HAVING count(*)>1 OR data->>'slug' IS NULL)
 OR EXISTS (SELECT 1 FROM object_traits t JOIN object_new n USING(slug)
  JOIN character_feature_definition f ON f.slug=t.data->>'slug')
 THEN RAISE EXCEPTION 'Collision de clé de capacité. Aucune modification.'; END IF;
END;
$check$;

\if :apply
CREATE TEMP TABLE object_inserted(id int PRIMARY KEY,slug text UNIQUE) ON COMMIT DROP;
WITH created AS (
 INSERT INTO beast (slug,name,source_url,challenge_rating,stat_block,creature_type,creature_subtypes,
                     familiar_eligibility,spirit_scaling,origin,owner_id,customized)
 SELECT slug,name,source_url,NULL,stat_block::json,'construct','[]'::json,
        'none',NULL,'OFFICIAL',NULL,FALSE
 FROM object_new ORDER BY slug RETURNING id,slug
)
INSERT INTO object_inserted SELECT id,slug FROM created;

INSERT INTO beast_natural_weapon
 (beast_id,source_key,name,attack_type,attack_bonus,damage_components,description,sort_order,source_hash,customized)
SELECT b.id,p.attack->>'sourceKey',p.attack->>'name',p.attack->>'attackType',
       (p.attack->>'attackBonus')::int,(p.attack->'damageComponents')::json,p.attack->>'description',
       0,p.attack->>'sourceHash',FALSE
FROM object_new p JOIN object_inserted b USING(slug);

INSERT INTO character_feature_definition
 (slug,name,description,activation_type,visible,custom,origin,owner_id,created_at,updated_at)
SELECT t.data->>'slug',t.data->>'name',t.data->>'description','passive',TRUE,FALSE,'OFFICIAL',NULL,NOW(),NOW()
FROM object_traits t JOIN object_inserted b USING(slug) ORDER BY b.id,t.position;

INSERT INTO beast_feature (beast_id,feature_definition_id,display_order)
SELECT b.id,f.id,t.position FROM object_traits t JOIN object_inserted b USING(slug)
JOIN character_feature_definition f ON f.slug=t.data->>'slug';

CREATE TEMP TABLE object_configured(id int PRIMARY KEY) ON COMMIT DROP;
WITH configured AS (
 UPDATE spell_definition s SET invocation_rule=r.wanted_rule::json
 FROM object_rule_plan r
 WHERE r.operation='À CONFIGURER' AND s.id=r.spell_id AND s.invocation_rule IS NULL
 AND s.origin='OFFICIAL' AND s.owner_id IS NULL AND s.edition='2014'
 RETURNING s.id
)
INSERT INTO object_configured SELECT id FROM configured;

DO $verify$
BEGIN
 IF (SELECT count(*) FROM object_inserted)<>(SELECT count(*) FROM object_new)
 OR (SELECT count(*) FROM beast_natural_weapon w JOIN object_inserted b ON b.id=w.beast_id)
      <>(SELECT count(*) FROM object_new)
 OR (SELECT count(*) FROM beast_feature bf JOIN object_inserted b ON b.id=bf.beast_id)
      <>(SELECT count(*) FROM object_traits t JOIN object_new n USING(slug))
 OR (SELECT count(*) FROM object_configured)<>(SELECT count(*) FROM object_rule_plan WHERE operation='À CONFIGURER')
 THEN RAISE EXCEPTION 'Import incomplet. Transaction annulée.'; END IF;
END;
$verify$;

SELECT s.slug,s.name,'CONFIGURÉ' AS operation FROM spell_definition s JOIN object_configured c USING(id) ORDER BY s.slug;
DROP VIEW object_traits;
COMMIT;
\echo Import validé et enregistré.
\else
DROP VIEW object_traits;
ROLLBACK;
\echo Simulation terminée : aucune ligne permanente ni séquence modifiée. Relancer avec -v apply=1 après validation.
\endif
