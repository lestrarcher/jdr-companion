import type { StartingEquipmentItem, StartingEquipmentPreview, StartingEquipmentRequirement } from '@core/services/starting-equipment.model';

export const sword: StartingEquipmentItem = { itemId: 1, importKey: 'sword', name: 'Épée', quantity: 1 };
const axe = { ...sword, itemId: 2, importKey: 'axe', name: 'Hache' };

export function equipmentFixture(): StartingEquipmentPreview {
  return {
    classConfigurations: [{
      id: 10, importKey: 'fixture-class', scope: 'official', error: null,
      view: {
        id: 10, importKey: 'fixture-class', sourceType: 'class', sourceSlug: 'fighter', deferredRequirements: [],
        entries: [
          { key: 'pack', path: 'fixed/pack', type: 'pack', available: true, pack: { id: 20, name: 'Sac', quantity: 1 }, items: [{ ...sword, quantity: 2 }] },
          { key: 'money', path: 'fixed/money', type: 'currency', available: true, amountCopper: 500 },
        ],
        groups: [{
          key: 'weapon', label: 'Armement', selectionCount: 1,
          options: [
            { key: 'two', label: 'Deux armes', available: true, unavailableReason: null, entries: [{
              key: 'weapons', path: 'groups/weapon/two/weapons', type: 'catalogue-choice', available: true,
              quantity: 1, selectionCount: 2, allowDuplicates: true, candidates: [sword, axe],
            }] },
            { key: 'one', label: 'Une arme', available: true, unavailableReason: null, entries: [
              { key: 'axe', path: 'groups/weapon/one/axe', type: 'item', available: true, items: [axe] },
            ] },
            { key: 'heavy', label: 'Armure lourde', available: false, unavailableReason: 'Maîtrise requise.', entries: [] },
          ],
        }],
      },
    }],
    backgroundConfigurations: [{
      id: 11, importKey: 'fixture-bg', scope: 'official', error: null,
      view: {
        id: 11, importKey: 'fixture-bg', sourceType: 'background', sourceSlug: 'fixture',
        entries: [
          { key: 'sword', path: 'fixed/sword', type: 'item', available: true, items: [sword] },
          { key: 'coins', path: 'fixed/coins', type: 'currency', available: true, amountCopper: 734 },
        ], groups: [], deferredRequirements: [],
      },
    }],
  };
}

export function trinketFixture(): StartingEquipmentRequirement {
  return {
    key: 'gothic-trinket', kind: 'trinket', selectionCount: 1, grantId: 31,
    mode: 'choose-or-roll', allowDuplicates: false, tableReady: true,
    table: { name: 'Table de test', dieSides: 100, sourceReference: null, entries: [
      { key: 'amber', from: 1, to: 20, name: 'Fil ambré', description: 'Un fil lisse.' },
      { key: 'glass', from: 21, to: 100, name: 'Feuille de verre', description: null },
    ] },
  };
}
