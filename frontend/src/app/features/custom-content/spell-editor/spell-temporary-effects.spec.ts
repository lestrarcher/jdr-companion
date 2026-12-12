import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Spell } from '@core/models/spell.model';
import { REFERENCE_EDITOR_SCOPE, REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';
import { SpellEditor } from './spell-editor';
import { SpellTemporaryEffects } from './spell-temporary-effects';
import { EffectEntry } from '../../dnd-reference/components/temporary-effect-manager/effect-editor.model';
import { TemporaryEffectManager } from '../../dnd-reference/components/temporary-effect-manager/temporary-effect-manager';

const library = '/api/reference/official/temporary-effects/editor';
const spell: Spell = {
  id: 51, slug: 'fixture-ward', name: 'Protection de fixture', originalName: null, level: 1, school: 'abjuration',
  castingTime: '1 action bonus', range: '18 mètres', duration: '10 minutes', description: 'Fixture', higherLevels: null,
  targetType: 'creature', multipleTargets: false, multipleTargetsProgression: null, multipleTargetsThreshold: null,
  materialDescription: null, materialCostCp: null, rulesVariant: null, sourceCode: null, sourceReference: null, sourceUrl: null,
  verbal: true, somatic: false, material: false, materialConsumed: false, concentration: true, ritual: false,
  classIds: [], classes: [], origin: 'OFFICIAL', edition: '2014', importKey: 'fixture:ward', editable: true, deletable: false,
};
const draft: EffectEntry = {key: 'official-fixture', version: 2, enabled: false, sourceType: 'standalone', sourceId: null, sourceName: 'Effet indépendant',
  definition: {name: 'Protection configurable', target: 'self', durationLabel: '10 minutes', equipmentConditions: [],
    modifiers: [{key: 'ac', type: 'armor-class-bonus', value: 2}], endOnShortRest: false, endOnLongRest: false}};
const linked: EffectEntry = {...draft, version: 3, enabled: true, sourceType: 'spell', sourceId: spell.id, sourceName: spell.name,
  definition: {...draft.definition, concentration: true, spellApplication: {importKey: 'fixture:ward', baseLevel: 1, maximumTargets: 1, additionalTargetsPerLevel: 0}}};
const detached: EffectEntry = {...draft, version: 4, hasLinkedHistory: true};

function setup(items: EffectEntry[] = [draft], canEdit = true, overrides: Partial<Spell> = {}) {
  TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
  const fixture = TestBed.createComponent(SpellTemporaryEffects);
  fixture.componentRef.setInput('spell', {...spell, ...overrides}); fixture.detectChanges();
  const http = TestBed.inject(HttpTestingController);
  http.expectOne(library).flush({items, canEdit}); fixture.detectChanges();
  return {fixture, http, c: fixture.componentInstance, root: fixture.nativeElement as HTMLElement};
}
function button(root: HTMLElement, label: string) {
  const result = Array.from(root.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent?.trim() === label);
  expect(result).toBeDefined(); return result!;
}
afterEach(() => { TestBed.inject(HttpTestingController).verify(); vi.restoreAllMocks(); TestBed.resetTestingModule(); });

describe('Official spell temporary effect relation', () => {
  it('allows slot progression for a single base target and saves subsequent changes without detaching',async()=>{
    const {fixture,http,c,root}=setup([draft],true,{level:2,multipleTargets:false,multipleTargetsProgression:'slot',multipleTargetsThreshold:3});
    c.select(draft.key);c.additionalTargets.set(1);fixture.detectChanges();await fixture.whenStable();
    expect((root.querySelector('input[min="0"]') as HTMLInputElement).disabled).toBe(false);
    button(root,'Associer l’effet').click();const create=http.expectOne(library+'/'+draft.key+'/spell');
    expect(create.request.body).toMatchObject({maximumTargets:1,additionalTargetsPerLevel:1});
    const associated={...linked,definition:{...linked.definition,spellApplication:{...linked.definition.spellApplication!,baseLevel:2,maximumTargets:1,additionalTargetsPerLevel:1}}};
    create.flush(associated);fixture.detectChanges();expect(c.additionalTargets()).toBe(1);
    c.additionalTargets.set(0);fixture.detectChanges();expect(c.targetingDirty()).toBe(true);
    vi.spyOn(window,'confirm').mockReturnValue(false);expect(c.canDiscard()).toBe(false);
    button(root,'Enregistrer le ciblage').click();const update=http.expectOne(library+'/'+draft.key+'/spell');
    expect(update.request.method).toBe('PATCH');expect(update.request.body).toEqual({spellId:51,expectedVersion:3,maximumTargets:1,additionalTargetsPerLevel:0});
    const saved={...associated,version:4,definition:{...associated.definition,spellApplication:{...associated.definition.spellApplication,additionalTargetsPerLevel:0}}};
    update.flush(saved);fixture.detectChanges();expect(c.targetingDirty()).toBe(false);expect(root.textContent).toContain('Version 4');
    c.load();http.expectOne(library).flush({items:[saved],canEdit:true});fixture.detectChanges();expect(c.additionalTargets()).toBe(0);
    http.expectNone(r=>r.method==='DELETE');
  });
  it('keeps target edits after a conflict and accepts new initial counts for a multiple-target spell',()=>{
    const {fixture,http,c,root}=setup([linked],true,{multipleTargets:true});
    c.maximumTargets.set(2);c.additionalTargets.set(1);fixture.detectChanges();
    button(root,'Enregistrer le ciblage').click();const req=http.expectOne(library+'/'+linked.key+'/spell');
    expect(req.request.body.maximumTargets).toBe(2);req.flush({}, {status:409,statusText:'Conflict'});fixture.detectChanges();
    expect(c.maximumTargets()).toBe(2);expect(c.associated()?.version).toBe(3);expect(root.textContent).toContain('Rechargez les effets');
    c.resetTargeting();expect(c.maximumTargets()).toBe(1);expect(c.targetingDirty()).toBe(false);
  });
  it('searches independent effects and posts their expected version with single-target defaults', () => {
    const {fixture, http, c, root} = setup([draft, {...linked, key: 'other', sourceId: 99}]);
    expect(root.textContent).toContain('Aucun effet temporaire associé');
    c.query.set('absent'); fixture.detectChanges();
    expect(root.textContent).toContain('Aucun effet indépendant');
    c.query.set('protection'); fixture.detectChanges();
    expect(root.querySelectorAll('.spell-card__select')).toHaveLength(1);
    root.querySelector<HTMLButtonElement>('.spell-card__select')!.click(); fixture.detectChanges();
    const busy = vi.fn(); c.busyChange.subscribe(busy);
    button(root, 'Associer l’effet').click(); fixture.detectChanges();
    const request = http.expectOne(library + '/' + draft.key + '/spell');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({spellId: 51, expectedVersion: 2, maximumTargets: 1, additionalTargetsPerLevel: 0});
    expect(c.canDiscard()).toBe(false);
    request.flush(linked); fixture.detectChanges();
    expect(root.textContent).toContain('Associé à Protection de fixture');
    expect(root.textContent).toContain('Nombre maximal de cibles : 1');
    expect(c.selectedKey()).toBe('');
    expect(busy.mock.calls).toEqual([[true], [false]]);
    http.expectNone(r => r.method === 'PATCH');
  });

  it('validates configurable target counts before association', () => {
    const {fixture, http, c, root} = setup([draft], true, {multipleTargets: true});
    c.select(draft.key); c.maximumTargets.set(3); c.additionalTargets.set(2); fixture.detectChanges();
    expect(button(root, 'Associer l’effet').disabled).toBe(true);
    c.additionalTargets.set(1); fixture.detectChanges();
    button(root, 'Associer l’effet').click();
    const request = http.expectOne(library + '/' + draft.key + '/spell');
    expect(request.request.body).toMatchObject({maximumTargets: 3, additionalTargetsPerLevel: 1});
    request.flush({...linked, definition: {...linked.definition, spellApplication: {...linked.definition.spellApplication!, maximumTargets: 3, additionalTargetsPerLevel: 1}}});
  });

  it('confirms dissociation, preserves historical status and permits reassociation', () => {
    const {fixture, http, c, root} = setup([linked]);
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    button(root, 'Dissocier l’effet').click(); http.expectNone(r => r.method === 'DELETE');
    confirm.mockReturnValue(true); button(root, 'Dissocier l’effet').click();
    const removal = http.expectOne(library + '/' + draft.key + '/spell');
    expect(removal.request.method).toBe('DELETE');
    expect(removal.request.body).toEqual({spellId: 51, expectedVersion: 3});
    removal.flush(detached); fixture.detectChanges();
    expect(root.textContent).toContain('Les occurrences déjà actives sont conservées');
    expect(c.associated()).toBeNull();
    c.select(draft.key); fixture.detectChanges(); button(root, 'Associer l’effet').click();
    const reattach = http.expectOne(library + '/' + draft.key + '/spell');
    expect(reattach.request.body.expectedVersion).toBe(4);
    reattach.flush({...linked, version: 5}); fixture.detectChanges();
    expect(root.textContent).toContain('Version 5');
  });

  it('shows conflicts without inventing a successful dissociation and reloads the shared relation', () => {
    const {fixture, http, root, c} = setup([linked]);
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    button(root, 'Dissocier l’effet').click();
    http.expectOne(library + '/' + draft.key + '/spell').flush({}, {status: 409, statusText: 'Conflict'});
    fixture.detectChanges();
    expect(root.querySelector('[role=alert]')?.textContent).toContain('Rechargez');
    expect(c.associated()?.version).toBe(3);
    button(root, 'Recharger les effets').click();
    http.expectOne(library).flush({items: [detached], canEdit: true}); fixture.detectChanges();
    expect(root.textContent).toContain('Aucun effet temporaire associé');
  });

  it('keeps the relation read-only for non-administrators', () => {
    const {root, c, http} = setup([linked], false);
    expect(root.textContent).toContain('Protection configurable');
    expect(root.textContent).not.toContain('Dissocier l’effet');
    c.maximumTargets.set(2); c.saveTargeting(); c.dissociate(); c.associate(); http.expectNone(r => r.method !== 'GET');
  });

  it('blocks association with unsaved spell changes or unsupported targeting', () => {
    const {fixture, c, root, http} = setup([draft], true, {targetType: null});
    c.select(draft.key); fixture.detectChanges();
    expect(button(root, 'Associer l’effet').disabled).toBe(true);
    fixture.componentRef.setInput('unsavedSpell', true); fixture.detectChanges();
    expect(root.textContent).toContain('Enregistrez les modifications du sort');
    c.associate(); http.expectNone(r => r.method !== 'GET');
  });

  it('cancels a previous read when the selected spell changes', () => {
    const {fixture, c, http} = setup();
    c.load(); const stale = http.expectOne(library);
    fixture.componentRef.setInput('spell', {...spell, id: 52}); fixture.detectChanges();
    expect(stale.cancelled).toBe(true);
    http.expectOne(library).flush({items: [linked], canEdit: true}); fixture.detectChanges();
    expect(c.associated()).toBeNull();
  });

  it('mounts the tab only in the official spell editor and protects unsaved selections', () => {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting(),
      {provide: REFERENCE_EDITOR_SCOPE, useValue: 'official'}, {provide: REFERENCE_VIEW_ORIGIN, useValue: 'OFFICIAL'}]});
    const fixture = TestBed.createComponent(SpellEditor); fixture.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    http.expectOne(r => r.url === '/api/reference/official/spells').flush({spells: [spell], total: 1, page: 1, pageSize: 25});
    http.expectOne('/api/reference/official/spells/options').flush({schools: [], classes: []}); fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;
    root.querySelector<HTMLButtonElement>('.spell-card__select')!.click(); fixture.detectChanges();
    http.expectOne(library).flush({items: [draft], canEdit: true}); fixture.detectChanges();
    expect(root.querySelector('label[for=spell-tab-effects]')?.textContent).toBe('Effets temporaires');
    root.querySelector<HTMLButtonElement>('app-spell-temporary-effects .spell-card__select')!.click(); fixture.detectChanges();
    vi.spyOn(window, 'confirm').mockReturnValue(false);
    expect(fixture.componentInstance.canDiscard()).toBe(false);
    expect(root.querySelector('app-spell-temporary-effects')).not.toBeNull();
  });

  it('renders the same current association in the effect General tab after reloading', async () => {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting(), {provide: REFERENCE_VIEW_ORIGIN, useValue: 'OFFICIAL'}]});
    const fixture = TestBed.createComponent(TemporaryEffectManager); fixture.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    http.expectOne(library).flush({items: [linked], canEdit: true}); fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;
    expect(root.querySelector('app-effect-general')?.textContent).toContain('Sort associé : Protection de fixture');
    button(root, 'Recharger la bibliothèque').click();
    http.expectOne(library).flush({items: [detached], canEdit: true}); fixture.detectChanges();
    await fixture.whenStable(); fixture.detectChanges();
    expect(root.querySelector('app-effect-general')?.textContent).toContain('Aucun sort associé');
    expect(root.querySelector('app-effect-general input')?.hasAttribute('disabled')).toBe(true);
    expect(Array.from(root.querySelectorAll('button')).some(b => b.textContent?.trim() === 'Supprimer')).toBe(false);
  });

  it('does not expose association controls in the personal spell editor', () => {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    const fixture = TestBed.createComponent(SpellEditor); fixture.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    const personal = {...spell, origin: 'CUSTOM' as const, importKey: null};
    http.expectOne(r => r.url === '/api/reference/custom/spells').flush({spells: [personal], total: 1, page: 1, pageSize: 25});
    http.expectOne('/api/reference/custom/spells/options').flush({schools: [], classes: []}); fixture.detectChanges();
    const root = fixture.nativeElement as HTMLElement;
    root.querySelector<HTMLButtonElement>('.spell-card__select')!.click(); fixture.detectChanges();
    expect(root.querySelector('label[for=spell-tab-effects]')).toBeNull();
    expect(root.querySelector('app-spell-temporary-effects')).toBeNull();
    http.expectNone(library);
  });
});
