import { describe, expect, it } from 'vitest';
import { evaluateEquipmentDraft, formatStartingMoney, initialDraft, resolveTrinketChoice } from './equipment-draft';

import { equipmentFixture, sword, trinketFixture } from './equipment-test-fixture';

describe('Starting equipment draft', () => {
  it('requires all choices, expands packs and aggregates quantities and coins by catalogue ID', () => {
    const preview = equipmentFixture();
    const draft = initialDraft(preview, true);
    expect(draft.classId).toBe(10);
    expect(draft.backgroundId).toBe(11);
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(false);
    draft.classChoices.groups['weapon'] = ['two'];
    draft.classChoices.entries['groups/weapon/two/weapons'] = [1];
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(false);
    draft.classChoices.entries['groups/weapon/two/weapons'] = [1, 1];
    const resolved = evaluateEquipmentDraft(preview, draft, true);
    expect(resolved.complete).toBe(true);
    expect(resolved.items).toEqual([{ ...sword, quantity: 5 }]);
    expect(resolved.amountCopper).toBe(1234);
    expect(formatStartingMoney(resolved.amountCopper)).toBe('12 po · 3 pa · 4 pc');
    expect(resolved.payload?.classChoices.entries).toEqual({ 'groups/weapon/two/weapons': [1, 1] });
    expect(equipmentFixture()).toEqual(preview);
  });

  it('refuses unavailable alternatives, invented IDs and repetitions when forbidden', () => {
    const preview = equipmentFixture();
    const draft = initialDraft(preview, true);
    draft.classChoices.groups['weapon'] = ['heavy'];
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(false);
    draft.classChoices.groups['weapon'] = ['two'];
    draft.classChoices.entries['groups/weapon/two/weapons'] = [1, 999];
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(false);
    preview.classConfigurations[0].view!.groups[0].options[0].entries[0].allowDuplicates = false;
    draft.classChoices.entries['groups/weapon/two/weapons'] = [1, 1];
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(false);
    draft.classChoices.entries['groups/weapon/two/weapons'] = [1, 2];
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(true);
    draft.classChoices.groups['weapon'] = ['one'];
    const resolved = evaluateEquipmentDraft(preview, draft, true);
    expect(resolved.complete).toBe(true);
    expect(resolved.payload?.classChoices.entries).toEqual({});
    expect(resolved.items.map(item => item.quantity).sort()).toEqual([1, 3]);
  });

  it('requires explicit scope selection and explicit handling when there is no background configuration', () => {
    const preview = equipmentFixture();
    preview.classConfigurations.push({ ...preview.classConfigurations[0], id: 12, scope: 'private', view: { ...preview.classConfigurations[0].view!, id: 12 } });
    preview.backgroundConfigurations = [];
    const draft = initialDraft(preview, true);
    expect(draft.classId).toBeNull();
    expect(draft.backgroundId).toBeNull();
    draft.classId = 12;
    draft.classChoices.groups['weapon'] = ['one'];
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(false);
    draft.backgroundId = 0;
    expect(evaluateEquipmentDraft(preview, draft, true).payload?.backgroundConfigurationId).toBeNull();
    expect(evaluateEquipmentDraft(preview, draft, true).payload?.backgroundChoices).toEqual({});
    draft.manual = true;
    expect(evaluateEquipmentDraft(null, draft, true)).toMatchObject({ complete: true, payload: null, items: [], amountCopper: 0 });
  });

  it('requires manual confirmation for deferred obligations and blocks excessive quantities', () => {
    const preview = equipmentFixture();
    preview.backgroundConfigurations[0].view!.deferredRequirements = [{ key: 'lucky-charm', kind: 'trinket', selectionCount: 1 }];
    const draft = initialDraft(preview, true);
    draft.classChoices.groups['weapon'] = ['one'];
    expect(evaluateEquipmentDraft(preview, draft, true).complete).toBe(false);
    draft.deferredManual = true;
    expect(evaluateEquipmentDraft(preview, draft, true).payload?.deferredHandling).toBe('manual');
    preview.classConfigurations[0].view!.entries[0].items![0].quantity = 9999;
    expect(evaluateEquipmentDraft(preview, draft, true)).toMatchObject({ limitExceeded: true, complete: false });
  });

  it('permits a class-only automatic grant when no background was selected', () => {
    const preview = equipmentFixture();
    const draft = initialDraft(preview, false);
    draft.classChoices.groups['weapon'] = ['one'];
    const result = evaluateEquipmentDraft(preview, draft, false);
    expect(result.complete).toBe(true);
    expect(result.amountCopper).toBe(500);
    expect(result.payload?.backgroundConfigurationId).toBeNull();
  });
  it('resolves a chosen trinket and removes only its own deferred requirement', () => {
    const preview = equipmentFixture();
    preview.backgroundConfigurations[0].view!.deferredRequirements = [trinketFixture(), { key: 'pet-mouse', kind: 'companion', selectionCount: 1 }];
    const draft = initialDraft(preview, true);
    draft.classChoices.groups['weapon'] = ['one'];
    draft.trinketChoices[31] = { grantId: 31, method: 'choose', keys: ['amber'] };
    let result = evaluateEquipmentDraft(preview, draft, true);
    expect(result.trinkets).toEqual([{ name: 'Fil ambré', description: 'Un fil lisse.' }]);
    expect(result.deferredRequirements.map(r => r.key)).toEqual(['pet-mouse']);
    expect(result.complete).toBe(false);
    draft.deferredManual = true;
    result = evaluateEquipmentDraft(preview, draft, true);
    expect(result.payload?.trinketChoices).toEqual([draft.trinketChoices[31]]);
  });

  it('matches inclusive roll ranges and checks duplicates by entry rather than number', () => {
    const requirement = { ...trinketFixture(), selectionCount: 2, mode: 'roll' as const };
    expect(resolveTrinketChoice(requirement, { grantId: 31, method: 'roll', rolls: [20, 21] })?.map(row => row.name)).toEqual(['Fil ambré', 'Feuille de verre']);
    expect(resolveTrinketChoice(requirement, { grantId: 31, method: 'roll', rolls: [1, 20] })).toBeNull();
    expect(resolveTrinketChoice(requirement, { grantId: 31, method: 'roll', rolls: [0, 100] })).toBeNull();
    expect(resolveTrinketChoice(requirement, { grantId: 31, method: 'choose', keys: ['amber', 'glass'] })).toBeNull();
    expect(resolveTrinketChoice({ ...requirement, allowDuplicates: true }, { grantId: 31, method: 'roll', rolls: [1, 20] })).toHaveLength(2);
  });

  it('does not resolve an empty table but allows the personal alternative when provided by the rule', () => {
    const requirement = { ...trinketFixture(), tableReady: false };
    expect(resolveTrinketChoice(requirement, { grantId: 31, method: 'choose', keys: ['amber'] })).toBeNull();
    expect(resolveTrinketChoice({ ...requirement, mode: 'choose-personal-or-roll' }, { grantId: 31, method: 'personal', name: ' Souvenir ', description: ' ' })).toEqual([{ name: 'Souvenir', description: null }]);
  });
});
