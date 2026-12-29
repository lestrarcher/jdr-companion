# Équipements de départ des classes — D&D 5e (règles historiques)

Le fichier JSON contient des données de configuration (clés de référence, choix et
quantités), pas des possessions de personnages. Le guerrier pilote conserve
strictement ses clés et son contenu validés. Les 12 autres classes complètent la
même liste. L'artificier est celui de la version 5e antérieure à la révision
2024, et non une classe du Manuel des joueurs 2014.

## Sources et adaptation

This work includes material taken from the System Reference Document 5.1
(“SRD 5.1”) by Wizards of the Coast LLC and available at
https://dnd.wizards.com/resources/systems-reference-document.
The SRD 5.1 is licensed under the Creative Commons Attribution 4.0
International License available at
https://creativecommons.org/licenses/by/4.0/legalcode.

Document de référence : https://media.wizards.com/2023/downloads/dnd/SRD_CC_v5.1.pdf

Les données du SRD ont été adaptées en français et structurées pour le catalogue
existant. Les données mécaniques de l'artificier (classe supplémentaire hors
SRD 5.1) ont été vérifiées à partir de la fiche de la classe historique et du
document officiel de 2019 :
https://media.wizards.com/2019/dnd/downloads/UA-Artificer2-2019.pdf .
Il ne s'agit pas d'une extension de la licence SRD à l'artificier.

## Conventions de l'import

- Une quantité est une unité du catalogue local (20 flèches = 20 unités,
  10 fléchettes = 10 unités). Les packs réutilisent leurs clés stables.
- Les options de répétition des armes au choix peuvent comporter deux
  exemplaires identiques. Les unités fixes et les choix sont indépendants.
- Les focaliseurs et instruments sont représentés par des listes explicites
  des objets officiels déjà présents. Le luth et les neuf autres instruments
  constituent deux alternatives pour le barde.
- Les carquois du rôdeur et du roublard sont référencés séparément des 20 flèches.
- Les options d'armes courantes/de guerre filtrent les objets ordinaires par
  groupe ; le mode de combat n'est filtré que lorsque la règle le précise.

## À traiter avant l'attribution effective

- Le clerc dispose de deux alternatives conditionnelles : groupe `weapon`,
  option `warhammer` (maîtrise du marteau de guerre), et groupe `armor`, option
  `chain-mail` (maîtrise de la cotte de mailles / armures lourdes). Elles sont
  conservées et signalées dans les libellés, mais le modèle actuel ne contient
  pas de condition de maîtrise. Avant de permettre ces choix dans le créateur,
  calculer et vérifier les maîtrises effectives de la race, de la classe et du
  domaine/sous-classe (côté serveur également). Ne pas traiter les libellés
  comme une validation métier.
- Le bouclier en bois du druide utilise la référence de bouclier ordinaire
  `phb2014-shield`, faute d'un objet spécifique dans le catalogue. Le matériau
  est indiqué dans le libellé de l'alternative, pas dans la définition d'objet.
- Le magicien référence le grimoire générique `phb2014-gear-spellbook`.
  La création du personnage devra vérifier comment ce grimoire s'articule
  avec le système de grimoires de sorts déjà présent, notamment pour éviter
  une double attribution ou un grimoire non fonctionnel.
- La richesse initiale alternative, les règles de multiclassage et l'équipement
  automatique sont hors périmètre. Les armes/armures/boucliers conservent
  les modes de quantité actuels du catalogue.
- L'import ne crée aucun objet manquant et ne modifie aucun équipement
  possédé. L'édition du référentiel et l'attribution restent des chantiers
  distincts.
