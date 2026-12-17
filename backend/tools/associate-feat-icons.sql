-- Associer les dons officiels aux images déjà présentes dans reference_icon.
-- psql -v ON_ERROR_STOP=1 -f backend/tools/associate-feat-icons.sql (simulation)
-- psql -v ON_ERROR_STOP=1 -v apply=true -f backend/tools/associate-feat-icons.sql (application)
-- Aucun INSERT d'image, aucun remplacement des associations existantes.
\set ON_ERROR_STOP on
\if :{?apply}
\else
    \set apply false
\endif
BEGIN;

CREATE TEMP TABLE feat_icon_stage (
    slug text PRIMARY KEY,
    sha256 text,
    source_feature_slug text,
    CHECK ((sha256 IS NULL) <> (source_feature_slug IS NULL))
) ON COMMIT DROP;

-- Les 39 slugs du manifeste feat-icons-import, une image représentative par don.
-- Cuir/Peur du dragon : réutiliser seulement une icône déjà posée sur leur capacité officielle homonyme.
INSERT INTO feat_icon_stage VALUES
    ('actor', '7e8f5242284d49a466c2c9f523c6862f2a4b27ffd9cb28feb00175faf8dc265c', NULL),
    ('alert', 'abb4dd733e9324c3a68cf7b54416196bcc00328ffff234bf64193c66c0a28487', NULL),
    ('athlete', '05292d05f3837109f59ab101b7a2b7628d12022984cfbd88e3d71cf0efa796a4', NULL),
    ('charger', '39dc8c36f2300d320543a187a7baee992d8813eb27a9f5acbc87ad582b77f1e7', NULL),
    ('crossbow-expert', 'de98c7662ffe7a42166878857d1f92b62f8e5fca138fdc1762dc3d0ed7ef61e3', NULL),
    ('defensive-duelist', '36aac14134f387c74d9ea130356ac46ec09c727d431adfab19d64de7c18b3888', NULL),
    ('dual-wielder', '1105a2be8c14394e9b2e823abe91980947e2831923ab855f5be46e568c9b458c', NULL),
    ('dungeon-delver', '8dbd2074ce6842bf226353a9b02639b4d85259e7ed1c855eadb8369ecdfea872', NULL),
    ('durable', 'ba538b658bf374eb161291ba6eb5a6faa8a58030c28491c1862d937a20820899', NULL),
    ('elemental-adept', '728660cb4c9c7554df81deb383dc6d9d11e8d1edb80167f3ccc2c5b39e21dc2d', NULL),
    ('great-weapon-master', 'baab11ee0701a0957fe18ddb15fb265e0e41c7783682770cc76c87f0fb1419b6', NULL),
    ('heavily-armored', 'ce5e414ec9dc6263e8a480bb27cd7aa699f702913c9b43667e04629f4ddd8067', NULL),
    ('heavy-armor-master', '197abf4de34b5e9402ee13b89fccbde607aa783c21084d337e0c32bef1a75fc3', NULL),
    ('lightly-armored', 'b55c662858f8e9aa6ad03738fdb3118fbeb2f3d6c11fb65463e1978c2a629908', NULL),
    ('lucky', 'b50fbeac4846307b33eef9af553ae3cd60b5400256f2616b632c71211a27c648', NULL),
    ('mage-slayer', '99d162003676ce05807b22da0376fc5bc6760e270b78787742e2e934abc7f134', NULL),
    ('magic-initiate-bard', '752d5b6be58562e590c5bbf8153a60fb3c79f79a07e1e24f44d7452f9ba1b280', NULL),
    ('magic-initiate-cleric', '43d179f636e3238ca08e7dabae16639b009ac4bc058072cdc49774859c71a276', NULL),
    ('magic-initiate-druid', 'd843624a9e846f9db3c599001cf1299d9572dbd5d8842d51c3803a52eca4d80e', NULL),
    ('magic-initiate-sorcerer', '4df09687728dc959fc181d1ce9490489ce955ab55c973f12f54b410c5dca9d15', NULL),
    ('magic-initiate-warlock', 'dd8fb10ec69298ef57eb93dac3ff08e876e30ad1a38c5721294c57049d18139e', NULL),
    ('magic-initiate-wizard', '7b35925e79b771aeefed26438bb4295d4e8b64f0839887b728f33fcde088feb2', NULL),
    ('martial-adept', '30b456e0ca141cb15e9c03d541b316cfc381dd06808d1f502f88ffd5946e3c86', NULL),
    ('medium-armor-master', 'fb2ac8e30b6376e6fafdc5ec8313c00301171f903b8be725a80d2329926fe5a5', NULL),
    ('mobile', 'a6871230fc4e8995a1a7ddf65e26a53d3f1020eaf2e7b3351c1cbfa01eaafba7', NULL),
    ('moderately-armored', 'e5a0b5484573116ff76278a88c0a0fcb06603c291caa230261c45d315aa4d85b', NULL),
    ('polearm-master', '3db2f7f1d44f7ae9fe87d61aa9a4406c6e78ed7ecf4c3967040b76623f3c52ae', NULL),
    ('resilient', 'b7a019707d43abb9ad32dd79d4e5464b3627327292a26edd33e41c71cab31564', NULL),
    ('ritual-caster', 'b8fc80ef0e4c41fd493c0951a143ee35a6059bb4d545777c38d73b150e7ee878', NULL),
    ('savage-attacker', 'ad59aacd02c0f8455f01aeb3561e74f72b6f21e4f151c2d981c2537e2e9ae383', NULL),
    ('sentinel', '66268ffa85da523ce85f5033c76f2cffa09bee1369dccb7e147bd7bb941d5b55', NULL),
    ('sharpshooter', '468c993c3441b83cb925aa7c2f91f1e7ef5cfcd1378bcac9f6cdfea444031d87', NULL),
    ('shield-master', 'd0fa5b8b6b29dadd92fd39ee77fbb59d17ecb45b0b9631cd80970ec2d941ac3b', NULL),
    ('skilled', 'df03bb13fecbaea534d0f02fee7009e68068fa774865be3f7c9e545f3e848cbd', NULL),
    ('spell-sniper', 'fc6c7cd5778c0c30cad240582ce0ddff3007e7b6babb4790662da500f4d444d1', NULL),
    ('tavern-brawler', '947348ba30b4789e9197580b32630aace3724c5bb787bb179285a24fd90ac602', NULL),
    ('tough', '04e5c01602ea982be01241dfc5c47b979500f9afff6956b04a62078581b1591c', NULL),
    ('war-caster', 'a48fe03007494f60ea845b680609eb04e41aa4a0409582c613e77120a6e69b20', NULL),
    ('weapon-master', '1ac42dc95f552a4997fad97aa85f58b90d2aedb64735047371025a222812aa50', NULL),
    ('dragon-hide', NULL, 'dragon-hide'),
    ('dragon-fear', NULL, 'dragon-fear');

CREATE TEMP TABLE feat_icon_plan ON COMMIT DROP AS
SELECT s.slug, f.id AS feat_id, f.name AS feat_name, f.icon_id AS previous_icon_id,
       COALESCE(i.id, source_icon.id) AS target_icon_id,
       COALESCE(i.name, source_icon.name) AS target_icon_name
FROM feat_icon_stage s
LEFT JOIN feat f ON f.slug=s.slug AND f.origin='OFFICIAL' AND f.owner_id IS NULL
LEFT JOIN reference_icon i ON i.sha256=s.sha256
LEFT JOIN character_feature_definition src_feature
    ON src_feature.slug=s.source_feature_slug AND src_feature.origin='OFFICIAL' AND src_feature.owner_id IS NULL
LEFT JOIN reference_icon source_icon ON source_icon.id=src_feature.icon_id;

UPDATE feat f SET icon_id=p.target_icon_id, updated_at=NOW()
FROM feat_icon_plan p
WHERE f.id=p.feat_id AND f.origin='OFFICIAL' AND f.owner_id IS NULL
    AND f.icon_id IS NULL AND p.target_icon_id IS NOT NULL;

SELECT p.slug, p.feat_name, p.target_icon_name AS proposed_icon,
       actual.name AS actual_icon,
       CASE
         WHEN p.feat_id IS NULL THEN 'Don absent'
         WHEN p.previous_icon_id IS NOT NULL AND p.previous_icon_id=p.target_icon_id THEN 'Déjà associé'
         WHEN p.previous_icon_id IS NOT NULL THEN 'Association existante préservée'
         WHEN p.target_icon_id IS NULL THEN 'Icône absente'
         WHEN f.icon_id=p.target_icon_id THEN 'Associé'
         ELSE 'Non associé'
       END AS statut
FROM feat_icon_plan p
LEFT JOIN feat f ON f.id=p.feat_id
LEFT JOIN reference_icon actual ON actual.id=f.icon_id
ORDER BY p.slug;

SELECT COUNT(*) AS dons_officiels,
       COUNT(icon_id) AS dons_avec_icone,
       COUNT(*)-COUNT(icon_id) AS dons_sans_icone
FROM feat WHERE origin='OFFICIAL' AND owner_id IS NULL;

\if :apply
    COMMIT;
\else
    ROLLBACK;
\endif
