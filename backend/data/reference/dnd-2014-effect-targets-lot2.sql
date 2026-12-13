\set ON_ERROR_STOP on
BEGIN;
CREATE TEMP TABLE effect_targets (import_key text PRIMARY KEY, target_type text, base_targets int, extra_targets int, spell_level int) ON COMMIT DROP;
INSERT INTO effect_targets VALUES
('aidedd-2014:charme-personne','creature',1,1,1),
('aidedd-2014:duel-force','creature',1,0,1),
('aidedd-2014:fleau','creature',3,1,1),
('aidedd-2014:fou-rire-de-tasha','creature',1,0,1),
('aidedd-2014:frayeur','creature',1,1,1),
('aidedd-2014:trait-ensorcele','creature',1,0,1),
('aidedd-2014:agrandissement-rapetissement','creature',1,0,2),
('aidedd-2014:attraction-terrestre','creature',1,0,2),
('aidedd-2014:couronne-du-dement','creature',1,0,2),
('aidedd-2014:cecite-surdite','creature',1,1,2),
('aidedd-2014:force-fantasmagorique','creature',1,0,2),
('aidedd-2014:rayon-affaiblissant','creature',1,0,2),
('aidedd-2014:suggestion','creature',1,0,2),
('aidedd-2014:epine-mentale','creature',1,0,2),
('aidedd-2014:ennemis-a-foison','creature',1,0,3),
('aidedd-2014:lenteur','creature',6,0,3),
('aidedd-2014:sieste','creature',3,1,3),
('aidedd-2014:assassin-imaginaire','creature',1,0,4),
('aidedd-2014:bannissement','creature',1,1,4),
('aidedd-2014:charme-monstre','creature',1,1,4),
('aidedd-2014:fleau-elementaire','creature',1,1,4),
('aidedd-2014:sphere-resiliente-d-otiluke','creature',1,0,4),
('aidedd-2014:domination-de-personne','creature',1,0,5),
('aidedd-2014:immobilisation-de-monstre','creature',1,1,5),
('aidedd-2014:immolation','creature',1,0,5),
('aidedd-2014:lien-telepathique-de-rary','creature',8,0,5),
('aidedd-2014:enervation','creature',1,0,5),
('aidedd-2014:danse-irresistible-d-otto','creature',1,0,6),
('aidedd-2014:prison-mentale','creature',1,0,6),
('aidedd-2014:mot-de-pouvoir-douloureux','creature',1,0,7),
('aidedd-2014:domination-de-monstre','creature',1,0,8),
('aidedd-2014:dedale','creature',1,0,8),
('aidedd-2014:emprisonnement','creature',1,0,9);
DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM effect_targets m WHERE (SELECT count(*) FROM spell_definition s WHERE s.import_key=m.import_key AND s.edition='2014' AND s.origin='OFFICIAL' AND s.owner_id IS NULL)<>1) THEN RAISE EXCEPTION 'Missing or duplicate spell'; END IF;
 IF EXISTS (SELECT 1 FROM effect_targets m JOIN spell_definition s USING(import_key) WHERE s.edition='2014' AND s.origin='OFFICIAL' AND s.owner_id IS NULL AND (s.level<>m.spell_level OR (s.target_type IS NOT NULL AND s.target_type<>m.target_type))) THEN RAISE EXCEPTION 'Existing targeting conflict'; END IF;
END $$;
UPDATE spell_definition s SET target_type=m.target_type,
 multiple_targets=CASE WHEN m.base_targets>1 THEN true ELSE s.multiple_targets END,
 multiple_targets_progression=CASE WHEN m.extra_targets>0 AND s.multiple_targets_progression IS NULL THEN 'slot' ELSE s.multiple_targets_progression END,
 multiple_targets_threshold=CASE WHEN m.extra_targets>0 AND s.multiple_targets_threshold IS NULL THEN s.level+1 ELSE s.multiple_targets_threshold END
FROM effect_targets m WHERE s.import_key=m.import_key AND s.edition='2014' AND s.origin='OFFICIAL' AND s.owner_id IS NULL;
COMMIT;
