import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { of } from 'rxjs';
import { FeatureDefinitionManager } from './feature-definition-manager';
import { ReferenceFeatureEditorApiService } from '@core/services/reference-feature-editor-api.service';
import { REFERENCE_READ_ONLY, REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';

afterEach(() => TestBed.resetTestingModule());
function setup(choiceAllowed = true) {
  const feature = { id: 1, name: 'Gift', slug: 'gift', origin: 'CUSTOM', editable: true, custom: true, activationType: 'passive', visible: true, resourceDefinition: null };
  const api = {
    getFeatures: () => of({ features: [feature], activationTypes: [] }), getResources: () => of({ resources: [] }),
    getFeatureSpellGrantOptions: () => of({ choiceAllowed, classes: [], spells: [{ id: 9, name: 'Spell', level: 2 }] }),
    getFeatureSpellGrants: () => of({ grants: [] }),
    addFeatureSpellGrant: vi.fn(() => of({ grants: [] })),
    configureFeatureSpellGrant: vi.fn(() => of({ grants: [] })),
  };
  TestBed.configureTestingModule({ imports: [FeatureDefinitionManager], providers: [
    { provide: REFERENCE_READ_ONLY, useValue: false }, { provide: REFERENCE_VIEW_ORIGIN, useValue: 'CUSTOM' },
  ] });
  TestBed.overrideComponent(FeatureDefinitionManager, { set: { providers: [{ provide: ReferenceFeatureEditorApiService, useValue: api }] } });
  const fixture = TestBed.createComponent(FeatureDefinitionManager);
  const component = fixture.componentInstance as any;
  component.selectedFeatureId.set(1); component.loadSpellGrants(1);
  return { fixture, component, api };
}
describe('Grant casting configuration', () => {
  it('keeps the selected icon in the draft and sends explicit removal', () => {
    const {component, api} = setup();
    component.editProficiencies = vi.fn(); component.loadFeatureAssignments = vi.fn();
    const saved = {...component.features()[0], iconId:12, iconUrl:'/api/reference/icons/image/fixture.png'};
    component.selectFeature(saved);
    expect(component.form.iconId).toBe(12);
    expect(component.form.iconUrl).toBe(saved.iconUrl);
    const update = vi.fn((_id, payload) => of({feature:{...saved,...payload}}));
    (api as any).updateFeature = update;
    component.save();
    expect(update).toHaveBeenLastCalledWith(1, expect.objectContaining({iconId:12}));
    component.form.iconId = null; component.save();
    expect(update).toHaveBeenLastCalledWith(1, expect.objectContaining({iconId:null}));
    expect(saved.iconId).toBe(12);
    component.startCreation(); expect(component.form.iconId).toBeNull();
  });
  it('keeps action grants in the draft and saves or removes them with the capability', () => {
    const {component, api} = setup();
    component.editProficiencies = vi.fn(); component.loadFeatureAssignments = vi.fn();
    const configuration = {hideParent:true, grants:[{action:'dash', section:'bonus', cost:0, condition:'', effect:''}]};
    const saved = {...component.features()[0], commonActionGrants:configuration};
    component.selectFeature(saved);
    expect(component.form.commonActionGrants).toEqual(configuration);
    expect(component.form.commonActionGrants).not.toBe(configuration);
    const update = vi.fn((_id, payload) => of({feature:{...saved,...payload}}));
    (api as any).updateFeature = update;
    component.save();
    expect(update).toHaveBeenLastCalledWith(1, expect.objectContaining({commonActionGrants:configuration}));
    component.form.commonActionGrants = null; component.save();
    expect(update).toHaveBeenLastCalledWith(1, expect.objectContaining({commonActionGrants:null}));
  });
  it('keeps modifiers in the parent draft and saves them with the feature', () => {
    const {fixture, component, api} = setup();
    const saved = {...component.features()[0], rollModifiers:[{key:'intuition',type:'skill-advantage',scope:'insight'}]};
    component.editProficiencies = vi.fn(); component.loadFeatureAssignments = vi.fn();
    component.selectFeature(saved);
    component.rollModifiers[0].scope = 'perception';
    expect(saved.rollModifiers[0].scope).toBe('insight');
    component.selectFeature(saved);
    expect(component.rollModifiers[0].scope).toBe('insight');
    component.rollModifiers = []; component.rollModifiersEdited = true;
    const update = vi.fn((_id, payload) => of({feature:{...saved,...payload}}));
    (api as any).updateFeature = update;
    component.save();
    expect(update).toHaveBeenCalledWith(1, expect.objectContaining({rollModifiers:[]}));
    expect(component.rollModifiersEdited).toBe(false);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.feature-editor-tabs button')).toHaveLength(7);
    component.startCreation(); expect(component.rollModifiers).toEqual([]);
  });
  it.each([false, true])('limits choice mode according to the server capability (%s)', async choiceAllowed => {
    const {fixture, component, api} = setup(choiceAllowed);
    component.startSpellGrant(); fixture.detectChanges(); await fixture.whenStable();
    expect(!!fixture.nativeElement.querySelector('[name="grantMode"] option[value="choice"]')).toBe(choiceAllowed);
    expect(fixture.nativeElement.querySelector('[name="grantMode"] option[value="fixed"]')).not.toBeNull();
    component.grantMode = 'choice'; component.grantSpellLevel = 1; component.addSpellGrant();
    if (choiceAllowed) expect(api.addFeatureSpellGrant).toHaveBeenCalledWith(1, expect.objectContaining({mode:'choice'}));
    else {
      expect(api.addFeatureSpellGrant).not.toHaveBeenCalled();
      component.grantMode = 'fixed'; component.grantSpellId = 9; component.addSpellGrant();
      expect(api.addFeatureSpellGrant).toHaveBeenCalledWith(1, expect.objectContaining({mode:'fixed',spellId:9}));
    }
  });
  it('edits the fixed spell of an existing grant', async () => {
    const { fixture, component, api } = setup();
    component.editSpellGrant({ id: 7, mode: 'fixed', spellId: 9, unlockLevel: 1, schools: [], castingAbility: 'WIS' });
    fixture.detectChanges(); await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('[name="grantSpellId"]').disabled).toBe(false);
    component.grantSpellId = 10; component.addSpellGrant();
    expect(api.configureFeatureSpellGrant).toHaveBeenCalledWith(1, 7, { spellId: 10, unlockLevel: 1, castingAbility: 'WIS' });
  });
  it('preserves multiple historical schools when editing a different field', () => {
    const { component, api } = setup();
    component.editSpellGrant({ id: 7, mode: 'choice', spellId: null, spellLevel: 1, classId: null, unlockLevel: 1, schools: ['conjuration','divination'], castingAbility: 'WIS' });
    component.addSpellGrant();
    expect(api.configureFeatureSpellGrant).toHaveBeenCalledWith(1, 7, expect.objectContaining({ schools: ['conjuration','divination'] }));
  });
  it.each([[true, false], [false, true], [true, true]])('creates free=%s slot=%s with base-level default and inheritance', async (free, slot) => {
    const { fixture, component, api } = setup();
    component.startSpellGrant(); component.grantSpellId = 9;
    component.freeCasting = free; component.standardCasting = slot;
    fixture.detectChanges(); await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('[name="standardCasting"]')).not.toBeNull();
    component.addSpellGrant();
    expect(api.addFeatureSpellGrant).toHaveBeenCalledWith(1, expect.objectContaining({ spellId: 9, castingAbility: null,
      casting: { freeUses: free ? 1 : 0, rechargeType: 'long-rest', castingLevel: 2, standardSlot: slot } }));
  });
  it('preserves legacy methods when editing only the ability and sends explicit new methods when requested', () => {
    const { component, api } = setup();
    component.editSpellGrant({ id: 7, mode: 'fixed', spellId: 9, unlockLevel: 1, castingAbility: 'CHOICE', freeUses: 1, rechargeType: 'long-rest',
      castingRules: { version: 1, methods: [{ kind: 'resource', cost: 2, castingLevel: 2 }, { kind: 'standard-slot' }] } });
    component.grantCastingAbility = 'WIS'; component.addSpellGrant();
    expect(api.configureFeatureSpellGrant).toHaveBeenLastCalledWith(1, 7, { castingAbility: 'WIS', spellId: 9, unlockLevel: 1 });
    component.configureCasting = true; component.freeRecharge = 'short-rest'; component.addSpellGrant();
    expect(api.configureFeatureSpellGrant).toHaveBeenLastCalledWith(1, 7, expect.objectContaining({ casting: { freeUses: 1, rechargeType: 'short-rest', castingLevel: 2, standardSlot: true } }));
  });
});
