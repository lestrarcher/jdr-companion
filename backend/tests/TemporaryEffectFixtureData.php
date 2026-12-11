<?php

declare(strict_types=1);

// Frozen test data; independent of the editable database catalogue.
return array (
  0 => 
  array (
    'key' => 'mage-armor',
    'spellApplication' => 
    array (
      'importKey' => 'aidedd-2014:armure-de-mage',
      'baseLevel' => 1,
      'maximumTargets' => 1,
      'additionalTargetsPerLevel' => 0,
    ),
    'version' => 1,
    'name' => 'Armure de mage',
    'sourceType' => 'spell',
    'sourceKey' => 'aidedd-2014:armure-de-mage',
    'target' => 'character',
    'durationLabel' => '8 heures',
    'stackingGroup' => 'mage-armor',
    'stackingPolicy' => 'replace',
    'manualRemoval' => true,
    'endOnShortRest' => false,
    'endOnLongRest' => true,
    'equipmentConditions' => 
    array (
      0 => 'no-armor',
    ),
    'modifiers' => 
    array (
      0 => 
      array (
        'key' => 'armor-class',
        'type' => 'armor-class-formula',
        'formula' => 
        array (
          'key' => 'mage-armor',
          'label' => 'Armure de mage',
          'type' => 'formula',
          'value' => 13,
          'dexterity' => 'full',
          'conditions' => 
          array (
            0 => 'no-armor',
          ),
        ),
      ),
    ),
  ),
  1 => 
  array (
    'key' => 'bladesong',
    'version' => 1,
    'name' => 'Chant de lame',
    'sourceType' => 'class-feature',
    'sourceKey' => 'bladesinging-bladesong',
    'target' => 'self',
    'durationLabel' => '1 minute',
    'stackingGroup' => 'bladesong',
    'stackingPolicy' => 'reject',
    'manualRemoval' => true,
    'endOnShortRest' => true,
    'endOnLongRest' => true,
    'equipmentConditions' => 
    array (
      0 => 'no-medium-heavy-armor',
      1 => 'no-shield',
    ),
    'activation' => 
    array (
      'type' => 'bonus_action',
      'uses' => 'proficiency-bonus',
      'recharge' => 'long-rest',
    ),
    'manualEndConditions' => 
    array (
      0 => 'Terminer l’effet si vous êtes neutralisé.',
      1 => 'Terminer l’effet si vous utilisez deux mains pour effectuer une attaque avec une arme.',
    ),
    'modifiers' => 
    array (
      0 => 
      array (
        'key' => 'armor-class',
        'type' => 'armor-class-bonus',
        'ability' => 'intelligence',
        'minimum' => 1,
      ),
      1 => 
      array (
        'key' => 'walking-speed',
        'type' => 'walking-speed-bonus',
        'value' => 3,
      ),
      2 => 
      array (
        'key' => 'acrobatics',
        'type' => 'skill-advantage',
        'scope' => 'acrobatics',
      ),
      3 => 
      array (
        'key' => 'concentration',
        'type' => 'saving-throw-bonus',
        'ability' => 'intelligence',
        'minimum' => 1,
        'scope' => 'constitution:concentration',
      ),
    ),
  ),
  2 => 
  array (
    'key' => 'rage',
    'version' => 1,
    'name' => 'Rage',
    'sourceType' => 'class-feature',
    'sourceKey' => 'rage',
    'target' => 'self',
    'durationLabel' => '1 minute',
    'stackingGroup' => 'rage',
    'stackingPolicy' => 'reject',
    'manualRemoval' => true,
    'endOnShortRest' => true,
    'endOnLongRest' => true,
    'equipmentConditions' => 
    array (
    ),
    'activation' => 
    array (
      'type' => 'bonus_action',
      'uses' => 'resource',
      'recharge' => 'long-rest',
      'classSlug' => 'barbarian',
      'unlimitedAtLevel' => 20,
    ),
    'manualEndConditions' => 
    array (
      0 => 'Fin anticipée si vous perdez connaissance.',
      1 => 'Avant Rage persistante (niveau 15 de barbare) : terminer si vous finissez votre tour sans avoir attaqué de créature hostile ni subi de dégâts depuis votre tour précédent.',
      2 => 'Vous pouvez terminer la Rage par une action bonus.',
    ),
    'modifiers' => 
    array (
      0 => 
      array (
        'key' => 'strength-checks',
        'type' => 'ability-check-advantage',
        'scope' => 'strength',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
        ),
      ),
      1 => 
      array (
        'key' => 'strength-saves',
        'type' => 'saving-throw-advantage',
        'scope' => 'strength',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
        ),
      ),
      2 => 
      array (
        'key' => 'melee-damage',
        'type' => 'weapon-damage-bonus',
        'scope' => 'melee:strength',
        'value' => 2,
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
        ),
        'classScaling' => 
        array (
          'class' => 'barbarian',
          'steps' => 
          array (
            0 => 
            array (
              'level' => 1,
              'value' => 2,
            ),
            1 => 
            array (
              'level' => 9,
              'value' => 3,
            ),
            2 => 
            array (
              'level' => 16,
              'value' => 4,
            ),
          ),
        ),
      ),
      3 => 
      array (
        'key' => 'spellcasting',
        'type' => 'restriction',
        'scope' => 'spellcasting',
      ),
      4 => 
      array (
        'key' => 'concentration',
        'type' => 'restriction',
        'scope' => 'concentration',
      ),
      5 => 
      array (
        'key' => 'resist-bludgeoning',
        'type' => 'damage-resistance',
        'scope' => 'bludgeoning',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
          1 => 'not-feature:totem-warrior-bear',
        ),
      ),
      6 => 
      array (
        'key' => 'resist-piercing',
        'type' => 'damage-resistance',
        'scope' => 'piercing',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
          1 => 'not-feature:totem-warrior-bear',
        ),
      ),
      7 => 
      array (
        'key' => 'resist-slashing',
        'type' => 'damage-resistance',
        'scope' => 'slashing',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
          1 => 'not-feature:totem-warrior-bear',
        ),
      ),
      8 => 
      array (
        'key' => 'bear-acid',
        'type' => 'damage-resistance',
        'scope' => 'acid',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      9 => 
      array (
        'key' => 'bear-bludgeoning',
        'type' => 'damage-resistance',
        'scope' => 'bludgeoning',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      10 => 
      array (
        'key' => 'bear-cold',
        'type' => 'damage-resistance',
        'scope' => 'cold',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      11 => 
      array (
        'key' => 'bear-fire',
        'type' => 'damage-resistance',
        'scope' => 'fire',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      12 => 
      array (
        'key' => 'bear-force',
        'type' => 'damage-resistance',
        'scope' => 'force',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      13 => 
      array (
        'key' => 'bear-lightning',
        'type' => 'damage-resistance',
        'scope' => 'lightning',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      14 => 
      array (
        'key' => 'bear-necrotic',
        'type' => 'damage-resistance',
        'scope' => 'necrotic',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      15 => 
      array (
        'key' => 'bear-piercing',
        'type' => 'damage-resistance',
        'scope' => 'piercing',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      16 => 
      array (
        'key' => 'bear-poison',
        'type' => 'damage-resistance',
        'scope' => 'poison',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      17 => 
      array (
        'key' => 'bear-radiant',
        'type' => 'damage-resistance',
        'scope' => 'radiant',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      18 => 
      array (
        'key' => 'bear-slashing',
        'type' => 'damage-resistance',
        'scope' => 'slashing',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      19 => 
      array (
        'key' => 'bear-thunder',
        'type' => 'damage-resistance',
        'scope' => 'thunder',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
    ),
  ),
  3 => 
  array (
    'key' => 'rage',
    'version' => 2,
    'name' => 'Rage',
    'sourceType' => 'class-feature',
    'sourceKey' => 'rage',
    'target' => 'self',
    'durationLabel' => '1 minute',
    'stackingGroup' => 'rage',
    'stackingPolicy' => 'reject',
    'manualRemoval' => true,
    'endOnShortRest' => true,
    'endOnLongRest' => true,
    'equipmentConditions' => 
    array (
    ),
    'activation' => 
    array (
      'type' => 'bonus_action',
      'uses' => 'resource',
      'recharge' => 'long-rest',
      'classSlug' => 'barbarian',
      'unlimitedAtLevel' => 20,
    ),
    'manualEndConditions' => 
    array (
      0 => 'Fin anticipée si vous perdez connaissance.',
      1 => 'Avant Rage persistante (niveau 15 de barbare) : terminer si vous finissez votre tour sans avoir attaqué de créature hostile ni subi de dégâts depuis votre tour précédent.',
      2 => 'Vous pouvez terminer la Rage par une action bonus.',
    ),
    'modifiers' => 
    array (
      0 => 
      array (
        'key' => 'strength-checks',
        'type' => 'ability-check-advantage',
        'scope' => 'strength',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
        ),
      ),
      1 => 
      array (
        'key' => 'strength-saves',
        'type' => 'saving-throw-advantage',
        'scope' => 'strength',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
        ),
      ),
      2 => 
      array (
        'key' => 'melee-damage',
        'type' => 'weapon-damage-bonus',
        'scope' => 'melee:strength',
        'value' => 2,
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
        ),
        'classScaling' => 
        array (
          'class' => 'barbarian',
          'steps' => 
          array (
            0 => 
            array (
              'level' => 1,
              'value' => 2,
            ),
            1 => 
            array (
              'level' => 9,
              'value' => 3,
            ),
            2 => 
            array (
              'level' => 16,
              'value' => 4,
            ),
          ),
        ),
      ),
      3 => 
      array (
        'key' => 'spellcasting',
        'type' => 'restriction',
        'scope' => 'spellcasting',
      ),
      4 => 
      array (
        'key' => 'concentration',
        'type' => 'restriction',
        'scope' => 'concentration',
      ),
      5 => 
      array (
        'key' => 'resist-bludgeoning',
        'type' => 'damage-resistance',
        'scope' => 'bludgeoning',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
          1 => 'not-feature:totem-warrior-bear',
        ),
      ),
      6 => 
      array (
        'key' => 'resist-piercing',
        'type' => 'damage-resistance',
        'scope' => 'piercing',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
          1 => 'not-feature:totem-warrior-bear',
        ),
      ),
      7 => 
      array (
        'key' => 'resist-slashing',
        'type' => 'damage-resistance',
        'scope' => 'slashing',
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
          1 => 'not-feature:totem-warrior-bear',
        ),
      ),
      8 => 
      array (
        'key' => 'bear-acid',
        'type' => 'damage-resistance',
        'scope' => 'acid',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      9 => 
      array (
        'key' => 'bear-bludgeoning',
        'type' => 'damage-resistance',
        'scope' => 'bludgeoning',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      10 => 
      array (
        'key' => 'bear-cold',
        'type' => 'damage-resistance',
        'scope' => 'cold',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      11 => 
      array (
        'key' => 'bear-fire',
        'type' => 'damage-resistance',
        'scope' => 'fire',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      12 => 
      array (
        'key' => 'bear-force',
        'type' => 'damage-resistance',
        'scope' => 'force',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      13 => 
      array (
        'key' => 'bear-lightning',
        'type' => 'damage-resistance',
        'scope' => 'lightning',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      14 => 
      array (
        'key' => 'bear-necrotic',
        'type' => 'damage-resistance',
        'scope' => 'necrotic',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      15 => 
      array (
        'key' => 'bear-piercing',
        'type' => 'damage-resistance',
        'scope' => 'piercing',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      16 => 
      array (
        'key' => 'bear-poison',
        'type' => 'damage-resistance',
        'scope' => 'poison',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      17 => 
      array (
        'key' => 'bear-radiant',
        'type' => 'damage-resistance',
        'scope' => 'radiant',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      18 => 
      array (
        'key' => 'bear-slashing',
        'type' => 'damage-resistance',
        'scope' => 'slashing',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      19 => 
      array (
        'key' => 'bear-thunder',
        'type' => 'damage-resistance',
        'scope' => 'thunder',
        'conditions' => 
        array (
          0 => 'feature:totem-warrior-bear',
        ),
      ),
      20 => 
      array (
        'key' => 'giant-thrown-damage',
        'type' => 'weapon-damage-bonus',
        'scope' => 'thrown:strength',
        'value' => 2,
        'conditions' => 
        array (
          0 => 'no-heavy-armor',
          1 => 'feature:giants-havoc',
        ),
        'classScaling' => 
        array (
          'class' => 'barbarian',
          'steps' => 
          array (
            0 => 
            array (
              'level' => 1,
              'value' => 2,
            ),
            1 => 
            array (
              'level' => 9,
              'value' => 3,
            ),
            2 => 
            array (
              'level' => 16,
              'value' => 4,
            ),
          ),
        ),
      ),
      21 => 
      array (
        'key' => 'giant-reach',
        'type' => 'reach-bonus',
        'value' => 1,
        'conditions' => 
        array (
          0 => 'feature:giants-havoc',
          1 => 'not-feature:demiurgic-colossus',
        ),
      ),
      22 => 
      array (
        'key' => 'colossus-reach',
        'type' => 'reach-bonus',
        'value' => 2,
        'conditions' => 
        array (
          0 => 'feature:giants-havoc',
          1 => 'feature:demiurgic-colossus',
        ),
      ),
      23 => 
      array (
        'key' => 'giant-size',
        'type' => 'minimum-size',
        'scope' => 'large',
        'conditions' => 
        array (
          0 => 'feature:giants-havoc',
        ),
      ),
    ),
  ),
  4 => 
  array (
    'key' => 'bless',
    'version' => 1,
    'name' => 'Bénédiction',
    'sourceType' => 'spell',
    'sourceKey' => 'bless',
    'target' => 'character',
    'durationLabel' => 'Jusqu’à 1 minute',
    'stackingGroup' => 'bless',
    'stackingPolicy' => 'coexist',
    'manualRemoval' => true,
    'endOnShortRest' => true,
    'endOnLongRest' => true,
    'equipmentConditions' => 
    array (
    ),
    'modifiers' => 
    array (
    ),
    'informationalBenefits' => 
    array (
      0 => 'Ajoutez 1d4 aux jets d’attaque et aux jets de sauvegarde pendant l’effet. Plusieurs Bénédictions ne cumulent pas leurs bonus.',
    ),
    'concentration' => true,
    'manualEndConditions' => 
    array (
      0 => 'L’effet prend fin lorsque la concentration du lanceur se termine.',
    ),
    'spellApplication' => 
    array (
      'importKey' => 'aidedd-2014:benediction',
      'baseLevel' => 1,
      'maximumTargets' => 3,
      'additionalTargetsPerLevel' => 1,
    ),
  ),
);
