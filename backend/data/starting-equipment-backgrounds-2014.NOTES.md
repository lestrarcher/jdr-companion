# Équipements des historiques — règles 5e antérieures à 2024

Le fichier JSON est volontairement distinct de celui des classes. Les six
configurations pilotes sont inchangées ; les 26 nouvelles portent le total à
32 historiques officiels, sans attribution aux personnages.

Les nouveaux objets génériques (34) et le pack du Hanté sont dans des fichiers
dédiés, de sorte que les imports habituels d'équipement et des sept sacs
conservent leurs données et leur comportement par défaut. Ordre d'import :

    php bin/console app:seed-adventuring-equipment --file=data/background-equipment-2014.json --dry-run
    php bin/console app:seed-adventuring-equipment --file=data/background-equipment-2014.json
    php bin/console app:seed-equipment-packs --file=data/background-equipment-packs-2014.json --dry-run
    php bin/console app:seed-equipment-packs --file=data/background-equipment-packs-2014.json
    php bin/console app:seed-starting-equipment --file=data/starting-equipment-backgrounds-2014.json --dry-run
    php bin/console app:seed-starting-equipment --file=data/starting-equipment-backgrounds-2014.json

Chaque commande est transactionnelle et relançable ; la simulation des
configurations suppose que les deux référentiels précédents sont déjà importés.

L'importeur refuse de remplacer une configuration déjà existante. Ne pas
importer une configuration à moitié terminée en espérant la compléter au
prochain lancement. Les six premières configurations demeurent identiques. Les exigences différées
ci-dessous seront traitées comme des octrois distincts, et non par réécriture
silencieuse d'une configuration existante.

## Sources et conventions

Références mécaniques (règles antérieures à la révision 2024) :

- Criminel : https://www.dndbeyond.com/sources/dnd/basic-rules-2014/personality-and-background
- Héros du peuple : https://www.dndbeyond.com/backgrounds/9-folk-hero
- Ermite : https://dnd5e.wikidot.com/background:hermit
- Courtisan : https://www.dungeonlib.com/en/2014/backgrounds/background-courtier
- Chasseur de primes urbain : https://www.dungeonlib.com/en/2014/backgrounds/background-urban-bounty-hunter
- Ciseleur de runes : https://www.caverns-and-creatures.com/backgrounds/rune-carver

Les données sont structurées en clés du catalogue local et quantités, sans
reprise des descriptions des historiques. Les slugs sont ceux du référentiel
du projet, non des slugs générés à partir des noms français.

- La monnaie est indépendante de la sacoche : 1 po = 100 pc. L'Ermite ne reçoit
  pas de sacoche supplémentaire.
- Les 17 outils d'artisan sont des références explicites, sans inclure les
  instruments, jeux, kits ou outils de voleur. Le Héros du peuple et le Ciseleur
  de runes choisissent chacun un ensemble. Ne pas confondre cette sélection
  avec un octroi de maîtrise ; l'UI pourra proposer l'outil déjà choisi pour la
  maîtrise, le cas échéant.
- Le vêtement sombre avec capuche du Criminel et l'étui contenant des notes de
  l'Ermite sont des variantes narratives des références standard. Les clés
  correspondantes sont `dark-clothes-with-hood` et `scroll-case-with-notes`.
  La présentation devra restituer ces précisions ; les objets du catalogue ne
  sont ni renommés ni modifiés.
- La tenue du Chasseur de primes urbain est un choix parmi les quatre familles
  de vêtements existantes. C'est une adaptation du choix ouvert à l'activité
  du personnage ; le MJ peut déterminer la tenue appropriée. Les prix de ces
  vêtements ne sont pas déduits de la monnaie reçue.
- Les 6 historiques ne demandent pas de tirage dans une table de babioles
  spécifique. Le choix général éventuel de babiole à la création reste un
  chantier séparé.

## Complément : 26 historiques

Sources mécaniques (pas de reprise des textes d'ambiance) :

- Acolyte : https://www.dndbeyond.com/backgrounds/7-acolyte
- Sage : https://www.dndbeyond.com/backgrounds/11-sage
- Noble et Soldat : https://www.dndbeyond.com/sources/dnd/basic-rules-2014/personality-and-background
- Artisan de guilde : https://dnd5e.wikidot.com/background:guild-artisan
- Artiste : https://dnd5e.wikidot.com/background:entertainer
- Charlatan : https://www.dungeonlib.com/en/2014/backgrounds/background-charlatan
- Enfant des rues : https://dnd5e.wikidot.com/background:urchin
- Marin : https://www.dungeonlib.com/en/2014/backgrounds/background-sailor
- Sauvageon : https://www.dungeonlib.com/en/2014/backgrounds/background-outlander
- Agent de faction : https://onyx5e.com/en/backgrounds/faction-agent/
- Artisan de clan : https://dnd5e.wikidot.com/background:clan-crafter
- Garde du guet et Enquêteur du guet : https://onyx5e.com/en/backgrounds/city-watch/ et https://onyx5e.com/en/backgrounds/variant-city-watch-investigator/
- Chevalier d'ordre : https://onyx5e.com/en/backgrounds/knight-of-the-order/
- Héritier : https://onyx5e.com/en/backgrounds/inheritor/
- Mercenaire vétéran : https://dnd5e.wikidot.com/background:mercenary-veteran
- Membre de tribu uthgardt : https://onyx5e.com/en/backgrounds/uthgardt-tribe-member/
- Noble d'Eauprofonde : https://onyx5e.com/en/backgrounds/waterdhavian-noble/
- Voyageur lointain : https://onyx5e.com/en/backgrounds/far-traveler/
- Érudit cloîtré : https://dnd5e.wikidot.com/background:cloistered-scholar
- Gigantin : https://onyx5e.com/en/backgrounds/giant-foundling/
- Enquêteur (VRGR) : https://dndroll.wikidot.com/backgrounds:investigator-ravenloft
- Hanté : https://www.aidedd.org/en/rules/background/haunted-one/
- Pack du Hanté : https://www.dndbeyond.com/equipment/191-monster-hunters-pack
- Égaré féerique et Employé du carnaval : https://www.dndbeyond.com/posts/1077-new-backgrounds-creating-characters-from-the

### Conventions et limites

- Toutes les pièces sont converties en cuivre. Le Hanté reçoit 10 pc (1 pa),
  le Voyageur lointain 500 pc et les deux historiques du carnaval 800 pc.
  La gemme de l'Artisan de clan et le bijou du Voyageur lointain valent chacun
  10 po mais restent des objets, jamais une somme créditée au portefeuille.
- Les objets narratifs sont des modèles génériques, avec prix et poids inconnus
  quand la règle ne donne pas de valeur. Ils sont non magiques et non équipables.
  La personnalisation du nom/de la description de la possession est à mettre
  en œuvre au moment de l'octroi ; le catalogue global ne doit jamais être
  renommé pour un seul personnage. Ces modèles ne confèrent aucune aptitude.
- Les vêtements/robes du guet, du carnaval et des lettrés, les lettres, le
  document de faction, etc. utilisent des objets existants appropriés ou des
  modèles génériques. La tenue de mercenaire se réfère aux vêtements de voyage ;
  le document de faction peut être un texte ou un code ; la sacoche existante
  représente aussi la bourse du Noble. L'Erudit possède bien deux sacoches
  (trousse d'écriture et monnaie), et le livre emprunté reste un livre ordinaire
  dont le statut narratif doit être conservé par l'UI.
- Le cabillot du Marin est un gourdin (arme courante), avec 15 mètres de corde
  en soie. Le bâton du Sauvageon est le bâton de combat ordinaire (quarterstaff),
  pas le focaliseur arcanique. Les flacons colorés du Charlatan sont dix
  exemplaires et les trois autres alternatives ne se cumulent pas avec celle-ci.
  Les quatre exemples sont représentés ; une escroquerie inventée reste une
  configuration personnalisée du MJ, non un choix actuellement géré.
- Le Hanté possède un huitième pack réutilisable (11 références, comprenant
  trois pieux et trois torches). Le symbole sacré du pack est générique, puisque
  le modèle de pack n'autorise pas de choix internes. Sa forme est à préciser
  sans créer de deuxième symbole. Ce symbole n'introduit pas de nouvelle
  mécanique de focaliseur.
- Les choix d'instruments (10), d'outils d'artisan (17) et de jeux (2) utilisent
  le catalogue actuel. Les deux jeux non encore présents (jeu d'échecs draconique
  et jeu des trois dragons) ne sont pas inventés ni créés sous des clés d'outils
  incohérentes : ils pourront être ajoutés au catalogue avec une évolution
  explicite des configurations. Aucun choix n'accorde de maîtrise. L'Artisan
  de clan et le Voyageur lointain ont un choix à filtrer côté serveur sur les
  maîtrises réelles (clés `proficient-artisan-tools` et
  `proficient-instrument-or-game`). Ce filtre n'est pas encore implémenté.
- Les objets d'une escroquerie, le trophée, l'insigne, les cartes, etc. peuvent
  nécessiter une précision narrative lors de la création. Une variante
  spécifique ne doit ni modifier un article global ni accorder des effets
  particuliers sans validation du MJ.

## Obligations différées — ne pas attribuer automatiquement ces configurations en l'état

`starting-equipment-background-deferred-2014.json` est une spécification de
données du prochain lot, non consommée par la commande actuelle. Chacune des
huit lignes est rattachée au slug d'historique ; aucune ne crée de possession
aujourd'hui. Les cinq règles de babioles sont des choix séparés de l'équipement
principal, et ne doivent pas être considérées comme une attribution
supplémentaire indifférenciée. Les tirages féeriques sont indépendants (doublons
possibles) ; le Marin et l'Enquêteur peuvent préférer un objet personnel au
tirage. La règle générale éventuelle de babiole à la création est distincte.

| Historique | Obligation restante |
|---|---|
| Employé du carnaval | 1 tirage féerique |
| Égaré féerique | 3 tirages féeriques |
| Hanté | 1 babiole gothique, choisie ou tirée |
| Enquêteur (VRGR) | Indice personnel ou 1 tirage horrifique |
| Marin | Porte-bonheur personnel ou 1 tirage général |
| Enfant des rues | Souris de compagnie non magique, pas un article marchand |
| Héritier | Héritage défini par le MJ, potentiellement magique |
| Membre de tribu uthgardt | Objet totémique ou tatouage, une seule alternative |

L'octroi effectif devra vérifier que toutes ces obligations sont satisfaites
(et les choix liés aux maîtrises), côté serveur, dans la transaction de
création. L'importeur de configurations n'est pas un service d'attribution.
Aucune édition de configuration existante, création de personnage, interface
ou migration n'est introduite par ce lot.

## Trois historiques locaux non configurés

- `captif-gobelin-argent-2015` : équipement textuel déjà fourni par le MJ ;
  déterminer la portée et l'outil d'artisan lié au travail forcé.
- `idiot-du-village` : définir l'équipement maison.
- `vagabond-des-brumes` : définir l'équipement maison.

Ne pas supposer leur portée officielle et ne pas créer de configuration
vide. L'éditeur de configurations privées/de campagne pourra les prendre en
charge ; le statut / contenu doit être confirmé dans le référentiel local.
