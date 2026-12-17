# Modificateurs de jets des objets

## Configuration

Référentiel D&D → Équipement / Objets personnalisés → sélectionner un objet → **Bonus** → Gérer les bonus.

Le même éditeur que les capacités est utilisé pour les compétences, tests de caractéristique, sauvegardes et concentration : avantage, désavantage, bonus fixe signé ou bonus calculé avec un modificateur de caractéristique et un minimum. La cible « Tous les jets de sauvegarde » permet de créer en une seule saisie les six lignes explicites (maximum total de 20 lignes, format historique inchangé). Les lignes peuvent ensuite être modifiées individuellement.

Enregistrer les bonus est une opération distincte des autres onglets. Annuler abandonne le brouillon. Une liste vide supprime les modificateurs configurés.

### Cape de protection

1. Vérifier dans Équipement que la cape est équipable et exige une harmonisation.
2. Dans Bonus, ajouter un jet de sauvegarde, cible Tous les jets de sauvegarde, type Bonus, valeur fixe +1 ; valider puis enregistrer.
3. Vérifier séparément le +1 à la CA déjà configuré : cette évolution ne modifie pas les effets de CA.
4. Sur un personnage qui possède la cape, tester équipée/harmonisée, équipée/non harmonisée, déséquipée/harmonisée. Vérifier tous les JdS et la concentration, les sources et la persistance après actualisation. Le bonus de CON compte une seule fois dans la concentration.
5. Tester une autre source de bonus pour vérifier le cumul.

## Architecture et limites

- Migration structurelle : `magic_item.roll_modifiers` JSON non nullable initialisé à une liste vide. Aucun objet ni exemplaire existant n'est automatiquement reconfiguré.
- Validation par `RollModifierSchema` (même contrat que les capacités). Les scopes de référence proviennent du serveur.
- Routes PUT dédiées `/dnd/items/{itemId}/roll-modifiers` (admin du référentiel officiel) et `/campaigns/{campaignId}/magic-items/{itemId}/roll-modifiers` (MJ autorisé, définition personnalisée appartenant au propriétaire et à la campagne). Comme les autres onglets, les anciens objets personnalisés sans campagne ne sont pas éditables dans cette vue.
- `CharacterRollModifierCollector` ajoute les contributions résolues des exemplaires actifs selon `CharacterMagicItem::isEffectActive()` : équipé + harmonisation lorsque requise. L'effet physique d'armure sur la Discrétion reste indépendant de l'harmonisation. Les contributions sont identifiées par exemplaire, clé, type et scope ; le moteur de profil les combine avec les capacités et effets temporaires. Pas de modification des règles existantes de cumul des sources distinctes.
- Les bonus sont présentés via les modificateurs conditionnels existants ; aucune mutation des caractéristiques, compétences, CA ou maîtrises.
- Les objets non équipables ne peuvent pas activer ces bonus. Les activations par possession seule, consommation ou conditions contextuelles ne sont pas dans ce lot.
- Le comportement des formes sauvages, des objets identiques cumulés et les autres mécanismes des objets ne sont pas redéfinis dans ce lot.
