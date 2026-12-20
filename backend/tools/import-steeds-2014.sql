-- JdR Companion : destriers D&D 2014.
-- 9 formes du bestiaire existant, griffon et péryton à créer si absents.
-- Sources : https://www.aidedd.org/dnd/monstres.php?vo=griffon
--           https://www.aidedd.org/dnd/monstres.php?vo=peryton
-- Simulation par défaut, -v apply=1 après vérification.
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
DO $pre$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='controlled_creature_group' AND column_name='mount_spell_id' AND table_schema=current_schema())
 THEN RAISE EXCEPTION 'Migration du lien de destrier manquante.'; END IF;
END;
$pre$;
CREATE TEMP TABLE mount_seed ON COMMIT DROP AS
SELECT * FROM jsonb_to_recordset($data$

[{"slug":"griffon","name":"Griffon","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=griffon","challenge_rating":"2","stat_block":{"size":"Large","armorClass":12,"hitPoints":59,"hitDice":"7d10+21","abilities":{"str":18,"dex":15,"con":16,"int":2,"wis":13,"cha":8},"speed":{"walk":9,"fly":24},"senses":{"darkvision":18,"passive_perception":15},"skills":{"perception":5},"languages":[],"damageResistances":[],"damageImmunities":[],"damageVulnerabilities":[],"conditionImmunities":[],"actions":[{"name":"Attaques multiples","description":"Enchaîne un coup de bec et une attaque de griffes."}],"traits":[]},"attacks":[{"sourceKey":"beak","name":"Bec","attackType":"melee","attackBonus":6,"damageComponents":[{"dice":"1d8+4","type":"piercing"}],"description":"Allonge : 1,50 m, une cible.","sourceHash":"7ad0439499cd03a78be7ab2682526257699c7257659ed56dc04bd3455deb61e3"},{"sourceKey":"claws","name":"Griffes","attackType":"melee","attackBonus":6,"damageComponents":[{"dice":"2d6+4","type":"slashing"}],"description":"Allonge : 1,50 m, une cible.","sourceHash":"505a6e5f041d20d8304127b2c9e941be39a3bfab8b668b0209a52634c96b24b4"}],"traits":[{"slug":"mount-2014-griffon-1","name":"Vue aiguisée","description":"Avantage aux tests de Perception faisant appel à la vue."}]},{"slug":"peryton","name":"Péryton","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=peryton","challenge_rating":"2","stat_block":{"size":"Medium","armorClass":13,"hitPoints":33,"hitDice":"6d8+6","abilities":{"str":16,"dex":12,"con":13,"int":9,"wis":12,"cha":10},"speed":{"walk":6,"fly":18},"senses":{"passive_perception":15},"skills":{"perception":5},"languages":["Comprend le commun et l’elfique, sans les parler"],"damageResistances":["Contondant, perforant et tranchant des attaques non magiques"],"damageImmunities":[],"damageVulnerabilities":[],"conditionImmunities":[],"actions":[{"name":"Attaques multiples","description":"Frappe une fois avec ses bois et une fois avec ses serres."}],"traits":[]},"attacks":[{"sourceKey":"gore","name":"Bois","attackType":"melee","attackBonus":5,"damageComponents":[{"dice":"1d8+3","type":"piercing"}],"description":"Allonge : 1,50 m, une cible.","sourceHash":"244319a2d5ed70ba384594a47d2d047e9fb30d0ae081197063da11c6fe860737"},{"sourceKey":"talons","name":"Serres","attackType":"melee","attackBonus":5,"damageComponents":[{"dice":"2d4+3","type":"piercing"}],"description":"Allonge : 1,50 m, une cible.","sourceHash":"aadf446834ed28ff8a5e610522cff0c65bdab4e367fdede6e34d8f3739a5ab60"}],"traits":[{"slug":"mount-2014-peryton-1","name":"Attaque en piqué","description":"Lors d’une descente en vol d’au moins 9 m en ligne droite vers sa cible, une attaque de mêlée réussie inflige 2d8 dégâts supplémentaires."},{"slug":"mount-2014-peryton-2","name":"Survol","description":"Peut quitter en volant la portée d’un adversaire sans provoquer d’attaque d’opportunité."},{"slug":"mount-2014-peryton-3","name":"Vue et odorat aiguisés","description":"Avantage aux tests de Perception fondés sur la vue ou l’odorat."}]}]
$data$::jsonb) AS p(slug text,name text,source_url text,challenge_rating text,stat_block jsonb,attacks jsonb,traits jsonb);
CREATE TEMP TABLE mount_rules ON COMMIT DROP AS
SELECT * FROM jsonb_to_recordset($rules$

[{"slug":"find-steed","base_level":2,"concentration":false,"names":["appel de destrier","trouver une monture","find steed"],"url":"https://www.aidedd.org/dnd/sorts.php?vf=appel-de-destrier","wanted_rule":{"kind":"mount","selectionMode":"player","durationMinutes":null,"concentrationEnd":"none","zeroHp":"manual","quantityTiers":[],"options":[{"key":"celestial","label":"Céleste","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["beast"],"requiredSubtypes":[],"referenceSlugs":["chameau","cheval-de-guerre","elan","molosse","poney"],"mountType":"celestial"},{"key":"fey","label":"Fée","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["beast"],"requiredSubtypes":[],"referenceSlugs":["chameau","cheval-de-guerre","elan","molosse","poney"],"mountType":"fey"},{"key":"fiend","label":"Fiélon","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["beast"],"requiredSubtypes":[],"referenceSlugs":["chameau","cheval-de-guerre","elan","molosse","poney"],"mountType":"fiend"}]}},{"slug":"find-greater-steed","base_level":4,"concentration":false,"names":["appel de destrier supérieur","trouver une monture supérieure","find greater steed"],"url":"https://www.aidedd.org/dnd/sorts.php?vf=appel-de-destrier-superieur","wanted_rule":{"kind":"mount","selectionMode":"player","durationMinutes":null,"concentrationEnd":"none","zeroHp":"manual","quantityTiers":[],"options":[{"key":"celestial","label":"Céleste","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["beast","celestial","monstrosity"],"requiredSubtypes":[],"referenceSlugs":["griffon","loup-sanguinaire","pegase","peryton","rhinoceros","tigre-a-dents-de-sabre"],"mountType":"celestial"},{"key":"fey","label":"Fée","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["beast","celestial","monstrosity"],"requiredSubtypes":[],"referenceSlugs":["griffon","loup-sanguinaire","pegase","peryton","rhinoceros","tigre-a-dents-de-sabre"],"mountType":"fey"},{"key":"fiend","label":"Fiélon","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["beast","celestial","monstrosity"],"requiredSubtypes":[],"referenceSlugs":["griffon","loup-sanguinaire","pegase","peryton","rhinoceros","tigre-a-dents-de-sabre"],"mountType":"fiend"}]}}]
$rules$::jsonb) AS r(slug text,base_level int,concentration boolean,names jsonb,url text,wanted_rule jsonb);
CREATE TEMP TABLE mount_attacks ON COMMIT DROP AS
SELECT p.slug,a.data,(a.ord-1)::int position FROM mount_seed p
CROSS JOIN LATERAL jsonb_array_elements(p.attacks) WITH ORDINALITY AS a(data,ord);
CREATE TEMP TABLE mount_traits ON COMMIT DROP AS
SELECT p.slug,t.data,(t.ord-1)::int position FROM mount_seed p
CROSS JOIN LATERAL jsonb_array_elements(p.traits) WITH ORDINALITY AS t(data,ord);

CREATE TEMP TABLE mount_forms ON COMMIT DROP AS
SELECT * FROM (VALUES
 ('cheval-de-guerre','beast'),('poney','beast'),('chameau','beast'),('elan','beast'),('molosse','beast'),
 ('griffon','monstrosity'),('pegase','celestial'),('peryton','monstrosity'),
 ('loup-sanguinaire','beast'),('rhinoceros','beast'),('tigre-a-dents-de-sabre','beast')
) AS f(slug,creature_type);
CREATE TEMP TABLE mount_plan ON COMMIT DROP AS
SELECT f.slug,coalesce(b.name,p.name,f.slug) AS name,
 CASE WHEN count(b.id) OVER (PARTITION BY f.slug)>1 THEN 'CONFLIT : PRÉSERVÉ'
  WHEN b.id IS NULL AND p.slug IS NOT NULL AND NOT EXISTS (
   SELECT 1 FROM beast x WHERE x.slug<>p.slug AND
     (lower(x.name)=lower(p.name) OR x.source_url=p.source_url OR (p.slug='peryton' AND lower(x.name)='peryton')))
    THEN 'À CRÉER'
  WHEN b.id IS NULL THEN 'ABSENT OU CONFLIT : NON ACTIVÉ'
  WHEN b.origin='OFFICIAL' AND b.owner_id IS NULL AND b.creature_type=f.creature_type
    AND b.spirit_scaling IS NULL
    AND jsonb_typeof(b.stat_block::jsonb->'armorClass')='number'
    AND jsonb_typeof(b.stat_block::jsonb->'hitPoints')='number'
    AND jsonb_typeof(b.stat_block::jsonb->'speed')='object'
    AND jsonb_typeof(b.stat_block::jsonb->'abilities')='object'
    AND NOT EXISTS (SELECT 1 FROM unnest(ARRAY['str','dex','con','int','wis','cha']) AS k
       WHERE jsonb_typeof(b.stat_block::jsonb->'abilities'->k) IS DISTINCT FROM 'number')
    THEN 'DÉJÀ OK'
  ELSE 'FICHE INCOMPATIBLE : PRÉSERVÉE' END AS operation
FROM mount_forms f LEFT JOIN beast b USING(slug) LEFT JOIN mount_seed p USING(slug);
CREATE TEMP TABLE mount_new ON COMMIT DROP AS
SELECT p.* FROM mount_seed p JOIN mount_plan q USING(slug) WHERE q.operation='À CRÉER';

CREATE TEMP TABLE mount_spell_matches ON COMMIT DROP AS
SELECT r.slug,count(s.id)::int AS matches,min(s.id) AS spell_id
FROM mount_rules r LEFT JOIN spell_definition s
 ON s.edition='2014' AND s.origin='OFFICIAL' AND s.owner_id IS NULL
 AND (s.slug=r.slug OR replace(lower(s.name),chr(8217),chr(39)) IN
     (SELECT jsonb_array_elements_text(r.names)) OR s.source_url=r.url)
GROUP BY r.slug;

CREATE TEMP TABLE mount_rule_plan ON COMMIT DROP AS
SELECT r.slug,s.slug AS matched_slug,s.name AS matched_name,s.id AS spell_id,r.wanted_rule,
 CASE
  WHEN m.matches=0 THEN 'SORT ABSENT : NON ACTIVÉ'
  WHEN m.matches>1 THEN 'CORRESPONDANCE AMBIGUË : NON ACTIVÉ'
  WHEN s.level<>r.base_level OR s.concentration IS DISTINCT FROM r.concentration THEN 'SORT INCOMPATIBLE : PRÉSERVÉ'
  WHEN s.invocation_rule::jsonb=r.wanted_rule THEN 'DÉJÀ CONFIGURÉ'
  WHEN s.invocation_rule IS NOT NULL THEN 'RÈGLE EXISTANTE : PRÉSERVÉE'
  WHEN EXISTS (SELECT 1 FROM jsonb_array_elements(r.wanted_rule->'options') o
    CROSS JOIN LATERAL jsonb_array_elements_text(o->'referenceSlugs') AS ref(slug)
    LEFT JOIN mount_plan p ON p.slug=ref.slug
    WHERE p.operation IS NULL OR p.operation NOT IN ('À CRÉER','DÉJÀ OK')) THEN 'PROFILS INCOMPATIBLES : NON ACTIVÉ'
  ELSE 'À CONFIGURER'
 END AS operation
FROM mount_rules r JOIN mount_spell_matches m USING(slug)
LEFT JOIN spell_definition s ON m.matches=1 AND s.id=m.spell_id;
\echo === Destriers ===
SELECT slug,name,operation FROM mount_plan ORDER BY name;
\echo === Sorts ===
SELECT slug,matched_slug,matched_name,operation FROM mount_rule_plan ORDER BY slug;
DO $check$
BEGIN
 IF (SELECT count(*) FROM mount_seed)<>2 OR (SELECT count(*) FROM mount_forms)<>11 OR (SELECT count(*) FROM mount_rules)<>2
 OR EXISTS (SELECT 1 FROM mount_seed GROUP BY slug HAVING count(*)>1 OR slug IS NULL)
 OR EXISTS (SELECT 1 FROM mount_plan GROUP BY slug HAVING count(*)>1)
 OR EXISTS (SELECT 1 FROM mount_rule_plan WHERE spell_id IS NOT NULL GROUP BY spell_id HAVING count(*)>1)
 THEN RAISE EXCEPTION 'Inventaire incohérent.'; END IF;
 IF EXISTS (SELECT 1 FROM mount_traits GROUP BY data->>'slug' HAVING count(*)>1 OR data->>'slug' IS NULL)
 OR EXISTS (SELECT 1 FROM mount_traits t JOIN mount_new n USING(slug)
  JOIN character_feature_definition f ON f.slug=t.data->>'slug')
 THEN RAISE EXCEPTION 'Collision de clé de capacité. Aucune modification.'; END IF;
END;
$check$;

\if :apply
CREATE TEMP TABLE mount_inserted(id int PRIMARY KEY,slug text UNIQUE) ON COMMIT DROP;
WITH created AS (
 INSERT INTO beast (slug,name,source_url,challenge_rating,stat_block,creature_type,creature_subtypes,
                     familiar_eligibility,spirit_scaling,origin,owner_id,customized)
 SELECT slug,name,source_url,challenge_rating,stat_block::json,'monstrosity','[]'::json,
        'none',NULL,'OFFICIAL',NULL,FALSE
 FROM mount_new ORDER BY slug RETURNING id,slug
)
INSERT INTO mount_inserted SELECT id,slug FROM created;

INSERT INTO beast_natural_weapon
 (beast_id,source_key,name,attack_type,attack_bonus,damage_components,description,sort_order,source_hash,customized)
SELECT b.id,a.data->>'sourceKey',a.data->>'name',a.data->>'attackType',
       (a.data->>'attackBonus')::int,(a.data->'damageComponents')::json,a.data->>'description',
       a.position,a.data->>'sourceHash',FALSE
FROM mount_attacks a JOIN mount_inserted b USING(slug);

INSERT INTO character_feature_definition
 (slug,name,description,activation_type,visible,custom,origin,owner_id,created_at,updated_at)
SELECT t.data->>'slug',t.data->>'name',t.data->>'description','passive',TRUE,FALSE,'OFFICIAL',NULL,NOW(),NOW()
FROM mount_traits t JOIN mount_inserted b USING(slug) ORDER BY b.id,t.position;
INSERT INTO beast_feature (beast_id,feature_definition_id,display_order)
SELECT b.id,f.id,t.position FROM mount_traits t JOIN mount_inserted b USING(slug)
JOIN character_feature_definition f ON f.slug=t.data->>'slug';
CREATE TEMP TABLE mount_configured(id int PRIMARY KEY) ON COMMIT DROP;
WITH configured AS (
 UPDATE spell_definition s SET invocation_rule=r.wanted_rule::json
 FROM mount_rule_plan r
 WHERE r.operation='À CONFIGURER' AND s.id=r.spell_id AND s.invocation_rule IS NULL
 AND s.origin='OFFICIAL' AND s.owner_id IS NULL AND s.edition='2014'
 RETURNING s.id
)
INSERT INTO mount_configured SELECT id FROM configured;
DO $verify$
BEGIN
 IF (SELECT count(*) FROM mount_inserted)<>(SELECT count(*) FROM mount_new)
 OR (SELECT count(*) FROM beast_natural_weapon w JOIN mount_inserted b ON b.id=w.beast_id)
      <>(SELECT count(*) FROM mount_attacks a JOIN mount_new n USING(slug))
 OR (SELECT count(*) FROM beast_feature bf JOIN mount_inserted b ON b.id=bf.beast_id)
      <>(SELECT count(*) FROM mount_traits t JOIN mount_new n USING(slug))
 OR (SELECT count(*) FROM mount_configured)<>(SELECT count(*) FROM mount_rule_plan WHERE operation='À CONFIGURER')
 THEN RAISE EXCEPTION 'Import incomplet. Transaction annulée.'; END IF;
END;
$verify$;
SELECT s.slug,s.name,'CONFIGURÉ' AS operation FROM spell_definition s JOIN mount_configured c USING(id) ORDER BY s.slug;
COMMIT;
\echo Import validé et enregistré.
\else
ROLLBACK;
\echo Simulation terminée : aucune ligne permanente ni séquence modifiée. Relancer avec -v apply=1 après validation.
\endif
