-- JdR Companion : morts-vivants, D&D 2014.
-- Données numériques issues des Basic Rules 2014 ; capacités reformulées.
-- Animation des morts, Création de mort-vivant, Danse macabre, Doigt de mort.
-- Après migration et déploiement du moteur de renouvellement.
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
 IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='controlled_creature_group' AND column_name='renewal_spell_id' AND table_schema=current_schema())
 OR NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name='controlled_creature' AND column_name='control_renewal_count' AND table_schema=current_schema())
 THEN RAISE EXCEPTION 'Migration de renouvellement manquante.'; END IF;
END;
$pre$;
CREATE TEMP TABLE necro_seed ON COMMIT DROP AS
SELECT * FROM jsonb_to_recordset($data$

[
{"slug":"squelette","name":"Squelette","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=skeleton","challenge_rating":"1/4","stat_block":{"size":"Medium","armorClass":13,"hitPoints":13,"hitDice":"2d8+4","abilities":{"str":10,"dex":14,"con":15,"int":6,"wis":8,"cha":5},"speed":{"walk":9},"senses":{"darkvision":18,"passive_perception":9},"languages":["Comprend les langues connues de son vivant, sans pouvoir parler"],"damageResistances":[],"damageImmunities":["poison"],"damageVulnerabilities":["bludgeoning"],"conditionImmunities":["exhaustion","poisoned"],"savingThrows":{},"skills":{},"actions":[],"traits":[]},"attacks":[{"sourceKey":"shortsword","name":"Épée courte","attackType":"melee","attackBonus":4,"damageComponents":[{"dice":"1d6+2","type":"piercing"}],"description":"Allonge : 1,50 m.","sourceHash":"e4f17aae17fd19e40199dab7a509eb26cfb6b5e73424770c8933fb91297fd820"},{"sourceKey":"shortbow","name":"Arc court","attackType":"ranged","attackBonus":4,"damageComponents":[{"dice":"1d6+2","type":"piercing"}],"description":"Portée : 24/96 m.","sourceHash":"1740e000de314553d3b3c5d6274ef132524b4188a025c0314b2c0a7f9127fca6"}],"traits":[]},
{"slug":"zombi","name":"Zombi","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=zombie","challenge_rating":"1/4","stat_block":{"size":"Medium","armorClass":8,"hitPoints":22,"hitDice":"3d8+9","abilities":{"str":13,"dex":6,"con":16,"int":3,"wis":6,"cha":5},"speed":{"walk":6},"senses":{"darkvision":18,"passive_perception":8},"languages":["Comprend les langues connues de son vivant, sans pouvoir parler"],"damageResistances":[],"damageImmunities":["poison"],"damageVulnerabilities":[],"conditionImmunities":["poisoned"],"savingThrows":{"wis":0},"skills":{},"actions":[],"traits":[]},"attacks":[{"sourceKey":"slam","name":"Coup","attackType":"melee","attackBonus":3,"damageComponents":[{"dice":"1d6+1","type":"bludgeoning"}],"description":"Allonge : 1,50 m.","sourceHash":"d042cf9bd6a9e7dbde0c6fd3fa63de6ac603ae8240af0a31e601afd0681a1992"}],"traits":[{"slug":"necromancy-2014-zombi-1","name":"Robustesse de mort-vivant","description":"À 0 PV suite à des dégâts, JdS de Constitution DD 5 + dégâts subis : en cas de réussite, reste à 1 PV. Ne s’applique pas aux dégâts radiants ni aux coups critiques."}]},
{"slug":"goule","name":"Goule","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=ghoul","challenge_rating":"1","stat_block":{"size":"Medium","armorClass":12,"hitPoints":22,"hitDice":"5d8","abilities":{"str":13,"dex":15,"con":10,"int":7,"wis":10,"cha":6},"speed":{"walk":9},"senses":{"darkvision":18,"passive_perception":10},"languages":["Commun"],"damageResistances":[],"damageImmunities":["poison"],"damageVulnerabilities":[],"conditionImmunities":["charmed","exhaustion","poisoned"],"savingThrows":{},"skills":{},"actions":[],"traits":[]},"attacks":[{"sourceKey":"bite","name":"Morsure","attackType":"melee","attackBonus":2,"damageComponents":[{"dice":"2d6+2","type":"piercing"}],"description":"Allonge : 1,50 m.","sourceHash":"11d960351227e9763886eb57d277d3af5d2fa66650c9b063b5ba35897a3181c5"},{"sourceKey":"claws","name":"Griffes","attackType":"melee","attackBonus":4,"damageComponents":[{"dice":"2d4+2","type":"slashing"}],"description":"Allonge : 1,50 m. Sauf elfe ou mort-vivant, JdS Constitution DD 10 ou paralysie 1 min. Nouveau jet à la fin de chaque tour pour mettre fin à l’effet.","sourceHash":"256479103dff5c6558f97c305edef71380efd215dbe89ae9f92fe9c0b75598b1"}],"traits":[]},
{"slug":"bleme","name":"Blême","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=ghast","challenge_rating":"2","stat_block":{"size":"Medium","armorClass":13,"hitPoints":36,"hitDice":"8d8","abilities":{"str":16,"dex":17,"con":10,"int":11,"wis":10,"cha":8},"speed":{"walk":9},"senses":{"darkvision":18,"passive_perception":10},"languages":["Commun"],"damageResistances":["necrotic"],"damageImmunities":["poison"],"damageVulnerabilities":[],"conditionImmunities":["charmed","exhaustion","poisoned"],"savingThrows":{},"skills":{},"actions":[],"traits":[]},"attacks":[{"sourceKey":"bite","name":"Morsure","attackType":"melee","attackBonus":3,"damageComponents":[{"dice":"2d8+3","type":"piercing"}],"description":"Allonge : 1,50 m.","sourceHash":"242e21c423e521e7a4eb1586a45c6537f0dcc2932ccc7ca2a394967f9051c197"},{"sourceKey":"claws","name":"Griffes","attackType":"melee","attackBonus":5,"damageComponents":[{"dice":"2d6+3","type":"slashing"}],"description":"Allonge : 1,50 m. Sauf mort-vivant, JdS Constitution DD 10 ou paralysie 1 min. Nouveau jet en fin de tour pour mettre fin à l’effet.","sourceHash":"6d987895bc0515ae98979642e4e8ec00619c3c26fa9dc89182c0f399ffa35164"}],"traits":[{"slug":"necromancy-2014-bleme-1","name":"Puanteur","description":"Au début de son tour, toute créature à 1,50 m du blême doit réussir un JdS Constitution DD 10 ou être empoisonnée jusqu’au début de son prochain tour. Une réussite protège de cette puanteur pendant 24 h."},{"slug":"necromancy-2014-bleme-2","name":"Résistance au renvoi","description":"Le blême et les goules dans un rayon de 9 m ont l’avantage aux sauvegardes contre les effets de renvoi des morts-vivants."}]},
{"slug":"necrophage","name":"Nécrophage","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=wight","challenge_rating":"3","stat_block":{"size":"Medium","armorClass":14,"hitPoints":45,"hitDice":"6d8+18","abilities":{"str":15,"dex":14,"con":16,"int":10,"wis":13,"cha":15},"speed":{"walk":9},"senses":{"darkvision":18,"passive_perception":13},"languages":["Langues connues de son vivant"],"damageResistances":["necrotic","Contondant, perforant et tranchant des attaques non magiques et non argentées"],"damageImmunities":["poison"],"damageVulnerabilities":[],"conditionImmunities":["exhaustion","poisoned"],"savingThrows":{},"skills":{"perception":3,"stealth":4},"actions":[{"name":"Attaques multiples","description":"Deux attaques à l’épée longue ou deux à l’arc long ; une attaque d’épée peut être remplacée par Absorption de vie."}],"traits":[]},"attacks":[{"sourceKey":"life-drain","name":"Absorption de vie","attackType":"melee","attackBonus":4,"damageComponents":[{"dice":"1d6+2","type":"necrotic"}],"description":"Allonge : 1,50 m. JdS Constitution DD 13 ou maximum de PV réduit des dégâts subis jusqu’au repos long. Mort si maximum à 0. Un humanoïde ainsi tué devient zombi après 24 h, sauf résurrection ou destruction du corps. Maximum de 12 zombis contrôlés.","sourceHash":"cfbbd081f1b2c196da185f23657588de43bd6f8ef2ddc2f589db735440c27360"},{"sourceKey":"longsword","name":"Épée longue","attackType":"melee","attackBonus":4,"damageComponents":[{"dice":"1d8+2","type":"slashing"}],"description":"Allonge : 1,50 m. À deux mains : 1d10+2 tranchants.","sourceHash":"ab5b24f57c292e91e075a9cf37c124dd5ee2e7afe6e9f8d959cc7b6396f19f78"},{"sourceKey":"longbow","name":"Arc long","attackType":"ranged","attackBonus":4,"damageComponents":[{"dice":"1d8+2","type":"piercing"}],"description":"Portée : 45/180 m.","sourceHash":"fb3bfe3c5092615b21b98fcedc7febc54e9d625b24042b2a5a139e6cf61b53f6"}],"traits":[{"slug":"necromancy-2014-necrophage-1","name":"Sensibilité au soleil","description":"En plein soleil : désavantage aux attaques et aux tests de Perception reposant sur la vue."}]},
{"slug":"momie","name":"Momie","source_url":"https://www.aidedd.org/dnd/monstres.php?vo=mummy","challenge_rating":"3","stat_block":{"size":"Medium","armorClass":11,"hitPoints":58,"hitDice":"9d8+18","abilities":{"str":16,"dex":8,"con":15,"int":6,"wis":10,"cha":12},"speed":{"walk":6},"senses":{"darkvision":18,"passive_perception":10},"languages":["Langues connues de son vivant"],"damageResistances":["Contondant, perforant et tranchant des attaques non magiques"],"damageImmunities":["necrotic","poison"],"damageVulnerabilities":["fire"],"conditionImmunities":["charmed","exhaustion","frightened","paralyzed","poisoned"],"savingThrows":{"wis":2},"skills":{},"actions":[{"name":"Regard terrifiant","description":"Une créature visible à 18 m capable de voir la momie : JdS Sagesse DD 11 ou effrayée jusqu’à la fin du prochain tour de la momie. Échec de 5 ou plus : aussi paralysée. Réussite : immunité à ce regard 24 h."},{"name":"Attaques multiples","description":"Peut employer son Regard terrifiant et frapper une fois de son poing."}],"traits":[]},"attacks":[{"sourceKey":"rotting-fist","name":"Poing putréfiant","attackType":"melee","attackBonus":5,"damageComponents":[{"dice":"2d6+3","type":"bludgeoning"},{"dice":"3d6","type":"necrotic"}],"description":"Allonge : 1,50 m. JdS Constitution DD 12 ou malédiction : plus de soins et maximum de PV réduit de 3d6 par 24 h ; à 0, corps réduit en poussière. Délivrance des malédictions ou magie équivalente met fin à l’effet.","sourceHash":"ae461aca5e875754342819bb61f6b7efcc59d5b718ca224cbbdbda5619b1c923"}],"traits":[]}
]
$data$::jsonb) AS p(slug text,name text,source_url text,challenge_rating text,stat_block jsonb,attacks jsonb,traits jsonb);
CREATE TEMP TABLE necro_rules ON COMMIT DROP AS
SELECT * FROM jsonb_to_recordset($rules$

[
{"slug":"animate-dead","base_level":3,"concentration":false,"names":["animation des morts","animate dead"],"url":"https://www.aidedd.org/dnd/sorts.php?vf=animation-des-morts","wanted_rule":{"kind":"controlled","selectionMode":"player","durationMinutes":1440,"concentrationEnd":"none","zeroHp":"end","quantityTiers":[],"options":[{"key":"create","label":"Animer de nouveaux morts-vivants","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["squelette","zombi"],"quantityMode":"up-to","quantityPerLevel":2},{"key":"renew","label":"Renouveler le contrôle","quantity":4,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["squelette","zombi"],"quantityMode":"up-to","quantityPerLevel":2,"action":"renew"}]}},
{"slug":"create-undead","base_level":6,"concentration":false,"names":["création de mort-vivant","create undead","création de morts-vivants"],"url":"https://www.aidedd.org/dnd/sorts.php?vf=creation-de-mort-vivant","wanted_rule":{"kind":"controlled","selectionMode":"player","durationMinutes":1440,"concentrationEnd":"none","zeroHp":"end","quantityTiers":[],"options":[{"key":"create-ghoul","label":"Animer des goules","quantity":3,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["goule"],"quantityMode":"up-to","quantityPerLevel":1},{"key":"renew-ghoul","label":"Renouveler les goules","quantity":3,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["goule"],"quantityMode":"up-to","quantityPerLevel":1,"action":"renew"},{"key":"create-ghast-wight","label":"Animer des blêmes ou nécrophages","quantity":2,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["bleme","necrophage"],"quantityMode":"up-to","quantityPerLevel":1,"minimumCastingLevel":8},{"key":"renew-ghast-wight","label":"Renouveler les blêmes ou nécrophages","quantity":2,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["bleme","necrophage"],"quantityMode":"up-to","quantityPerLevel":1,"action":"renew","minimumCastingLevel":8},{"key":"create-mummy","label":"Animer des momies","quantity":2,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["momie"],"quantityMode":"up-to","minimumCastingLevel":9},{"key":"renew-mummy","label":"Renouveler les momies","quantity":2,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["momie"],"quantityMode":"up-to","action":"renew","minimumCastingLevel":9}]}},
{"slug":"danse-macabre","base_level":5,"concentration":true,"names":["danse macabre","dance macabre","danse macabre"],"url":"https://www.aidedd.org/dnd/sorts.php?vf=danse-macabre","wanted_rule":{"kind":"summon","selectionMode":"player","durationMinutes":60,"concentrationEnd":"end","zeroHp":"end","quantityTiers":[],"options":[{"key":"create","label":"Animer des squelettes ou zombis","quantity":5,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["squelette","zombi"],"quantityMode":"up-to","quantityPerLevel":2,"casterDamageBonus":true}]}},
{"slug":"finger-of-death","base_level":7,"concentration":false,"names":["doigt de mort","finger of death"],"url":"https://www.aidedd.org/dnd/sorts.php?vf=doigt-de-mort","wanted_rule":{"kind":"controlled","selectionMode":"player","durationMinutes":null,"concentrationEnd":"none","zeroHp":"end","quantityTiers":[],"options":[{"key":"skip","label":"Aucun zombi — aucun humanoïde tué","quantity":0,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":[],"requiredSubtypes":[],"referenceSlugs":[],"action":"skip"},{"key":"create","label":"Humanoïde tué — créer un zombi","quantity":1,"maximumChallengeRating":null,"challengeRatingPerLevel":0,"creatureTypes":["undead"],"requiredSubtypes":[],"referenceSlugs":["zombi"]}]}}
]
$rules$::jsonb) AS r(slug text,base_level int,concentration boolean,names jsonb,url text,wanted_rule jsonb);
CREATE TEMP TABLE necro_attacks ON COMMIT DROP AS
SELECT p.slug,a.data,(a.ord-1)::int position FROM necro_seed p
CROSS JOIN LATERAL jsonb_array_elements(p.attacks) WITH ORDINALITY AS a(data,ord);
CREATE TEMP TABLE necro_traits ON COMMIT DROP AS
SELECT p.slug,t.data,(t.ord-1)::int position FROM necro_seed p
CROSS JOIN LATERAL jsonb_array_elements(p.traits) WITH ORDINALITY AS t(data,ord);

CREATE TEMP TABLE necro_plan ON COMMIT DROP AS
SELECT p.slug,p.name,
 CASE
  WHEN EXISTS (SELECT 1 FROM beast x WHERE x.slug<>p.slug AND
      (lower(x.name)=lower(p.name) OR x.source_url=p.source_url
        OR (p.slug='zombi' AND (x.slug='zombie' OR lower(x.name)='zombie'))))
       THEN 'CONFLIT NOM OU SOURCE : PRÉSERVÉ'
  WHEN b.id IS NULL THEN 'À CRÉER'
  WHEN b.origin='OFFICIAL' AND b.owner_id IS NULL AND NOT b.customized
    AND b.creature_type='undead' AND b.challenge_rating=p.challenge_rating
    AND b.familiar_eligibility='none' AND b.spirit_scaling IS NULL
    AND b.creature_subtypes::jsonb='[]'::jsonb AND b.stat_block::jsonb=p.stat_block
    AND (SELECT count(*) FROM beast_natural_weapon w WHERE w.beast_id=b.id)=jsonb_array_length(p.attacks)
    AND NOT EXISTS (SELECT 1 FROM necro_attacks a WHERE a.slug=p.slug AND NOT EXISTS (
        SELECT 1 FROM beast_natural_weapon w WHERE w.beast_id=b.id
        AND w.source_key=a.data->>'sourceKey' AND w.name=a.data->>'name'
        AND w.attack_type=a.data->>'attackType' AND w.attack_bonus=(a.data->>'attackBonus')::int
        AND w.damage_components::jsonb=a.data->'damageComponents' AND w.description=a.data->>'description'))
    AND (SELECT count(*) FROM beast_feature bf WHERE bf.beast_id=b.id)=jsonb_array_length(p.traits)
    AND NOT EXISTS (SELECT 1 FROM necro_traits t WHERE t.slug=p.slug AND NOT EXISTS (
      SELECT 1 FROM beast_feature bf JOIN character_feature_definition cf ON cf.id=bf.feature_definition_id
      WHERE bf.beast_id=b.id AND cf.slug=t.data->>'slug' AND cf.name=t.data->>'name'
       AND cf.description=t.data->>'description' AND cf.visible IS TRUE
       AND cf.origin='OFFICIAL' AND cf.owner_id IS NULL AND bf.display_order=t.position))
       THEN 'DÉJÀ OK'
  ELSE 'FICHE EXISTANTE : PRÉSERVÉE'
 END AS operation
FROM necro_seed p LEFT JOIN beast b ON b.slug=p.slug;
CREATE TEMP TABLE necro_new ON COMMIT DROP AS
SELECT p.* FROM necro_seed p JOIN necro_plan q USING(slug) WHERE q.operation='À CRÉER';

CREATE TEMP TABLE necro_spell_matches ON COMMIT DROP AS
SELECT r.slug,count(s.id)::int AS matches,min(s.id) AS spell_id
FROM necro_rules r LEFT JOIN spell_definition s
 ON s.edition='2014' AND s.origin='OFFICIAL' AND s.owner_id IS NULL
 AND (s.slug=r.slug OR replace(lower(s.name),chr(8217),chr(39)) IN
     (SELECT jsonb_array_elements_text(r.names)) OR s.source_url=r.url)
GROUP BY r.slug;

CREATE TEMP TABLE necro_rule_plan ON COMMIT DROP AS
SELECT r.slug,s.slug AS matched_slug,s.name AS matched_name,s.id AS spell_id,r.wanted_rule,
 CASE
  WHEN m.matches=0 THEN 'SORT ABSENT : NON ACTIVÉ'
  WHEN m.matches>1 THEN 'CORRESPONDANCE AMBIGUË : NON ACTIVÉ'
  WHEN s.level<>r.base_level OR s.concentration IS DISTINCT FROM r.concentration THEN 'SORT INCOMPATIBLE : PRÉSERVÉ'
  WHEN s.invocation_rule::jsonb=r.wanted_rule THEN 'DÉJÀ CONFIGURÉ'
  WHEN s.invocation_rule IS NOT NULL THEN 'RÈGLE EXISTANTE : PRÉSERVÉE'
  WHEN EXISTS (SELECT 1 FROM jsonb_array_elements(r.wanted_rule->'options') o
    CROSS JOIN LATERAL jsonb_array_elements_text(o->'referenceSlugs') AS ref(slug)
    LEFT JOIN necro_plan p ON p.slug=ref.slug
    WHERE p.operation IS NULL OR p.operation NOT IN ('À CRÉER','DÉJÀ OK')) THEN 'PROFILS INCOMPATIBLES : NON ACTIVÉ'
  ELSE 'À CONFIGURER'
 END AS operation
FROM necro_rules r JOIN necro_spell_matches m USING(slug)
LEFT JOIN spell_definition s ON m.matches=1 AND s.id=m.spell_id;
\echo === Morts-vivants ===
SELECT p.name,p.challenge_rating AS fp,p.stat_block->>'armorClass' AS ca,p.stat_block->>'hitPoints' AS pv,q.operation
FROM necro_seed p JOIN necro_plan q USING(slug) ORDER BY p.name;
\echo === Sorts ===
SELECT slug,matched_slug,matched_name,operation FROM necro_rule_plan ORDER BY slug;
DO $check$
BEGIN
 IF (SELECT count(*) FROM necro_seed)<>6 OR (SELECT count(*) FROM necro_rules)<>4
 OR EXISTS (SELECT 1 FROM necro_seed GROUP BY slug HAVING count(*)>1 OR slug IS NULL)
 OR EXISTS (SELECT 1 FROM necro_plan GROUP BY slug HAVING count(*)>1)
 OR EXISTS (SELECT 1 FROM necro_rule_plan WHERE spell_id IS NOT NULL GROUP BY spell_id HAVING count(*)>1)
 THEN RAISE EXCEPTION 'Inventaire incohérent.'; END IF;
 IF EXISTS (SELECT 1 FROM necro_traits GROUP BY data->>'slug' HAVING count(*)>1 OR data->>'slug' IS NULL)
 OR EXISTS (SELECT 1 FROM necro_traits t JOIN necro_new n USING(slug)
  JOIN character_feature_definition f ON f.slug=t.data->>'slug')
 THEN RAISE EXCEPTION 'Collision de clé de capacité. Aucune modification.'; END IF;
END;
$check$;

\if :apply
CREATE TEMP TABLE necro_inserted(id int PRIMARY KEY,slug text UNIQUE) ON COMMIT DROP;
WITH created AS (
 INSERT INTO beast (slug,name,source_url,challenge_rating,stat_block,creature_type,creature_subtypes,
                     familiar_eligibility,spirit_scaling,origin,owner_id,customized)
 SELECT slug,name,source_url,challenge_rating,stat_block::json,'undead','[]'::json,
        'none',NULL,'OFFICIAL',NULL,FALSE
 FROM necro_new ORDER BY slug RETURNING id,slug
)
INSERT INTO necro_inserted SELECT id,slug FROM created;

INSERT INTO beast_natural_weapon
 (beast_id,source_key,name,attack_type,attack_bonus,damage_components,description,sort_order,source_hash,customized)
SELECT b.id,a.data->>'sourceKey',a.data->>'name',a.data->>'attackType',
       (a.data->>'attackBonus')::int,(a.data->'damageComponents')::json,a.data->>'description',
       a.position,a.data->>'sourceHash',FALSE
FROM necro_attacks a JOIN necro_inserted b USING(slug);

INSERT INTO character_feature_definition
 (slug,name,description,activation_type,visible,custom,origin,owner_id,created_at,updated_at)
SELECT t.data->>'slug',t.data->>'name',t.data->>'description','passive',TRUE,FALSE,'OFFICIAL',NULL,NOW(),NOW()
FROM necro_traits t JOIN necro_inserted b USING(slug) ORDER BY b.id,t.position;
INSERT INTO beast_feature (beast_id,feature_definition_id,display_order)
SELECT b.id,f.id,t.position FROM necro_traits t JOIN necro_inserted b USING(slug)
JOIN character_feature_definition f ON f.slug=t.data->>'slug';
CREATE TEMP TABLE necro_configured(id int PRIMARY KEY) ON COMMIT DROP;
WITH configured AS (
 UPDATE spell_definition s SET invocation_rule=r.wanted_rule::json
 FROM necro_rule_plan r
 WHERE r.operation='À CONFIGURER' AND s.id=r.spell_id AND s.invocation_rule IS NULL
 AND s.origin='OFFICIAL' AND s.owner_id IS NULL AND s.edition='2014'
 RETURNING s.id
)
INSERT INTO necro_configured SELECT id FROM configured;
DO $verify$
BEGIN
 IF (SELECT count(*) FROM necro_inserted)<>(SELECT count(*) FROM necro_new)
 OR (SELECT count(*) FROM beast_natural_weapon w JOIN necro_inserted b ON b.id=w.beast_id)
      <>(SELECT count(*) FROM necro_attacks a JOIN necro_new n USING(slug))
 OR (SELECT count(*) FROM beast_feature bf JOIN necro_inserted b ON b.id=bf.beast_id)
      <>(SELECT count(*) FROM necro_traits t JOIN necro_new n USING(slug))
 OR (SELECT count(*) FROM necro_configured)<>(SELECT count(*) FROM necro_rule_plan WHERE operation='À CONFIGURER')
 THEN RAISE EXCEPTION 'Import incomplet. Transaction annulée.'; END IF;
END;
$verify$;
SELECT s.slug,s.name,'CONFIGURÉ' AS operation FROM spell_definition s JOIN necro_configured c USING(id) ORDER BY s.slug;
COMMIT;
\echo Import validé et enregistré.
\else
ROLLBACK;
\echo Simulation terminée : aucune ligne permanente ni séquence modifiée. Relancer avec -v apply=1 après validation.
\endif
