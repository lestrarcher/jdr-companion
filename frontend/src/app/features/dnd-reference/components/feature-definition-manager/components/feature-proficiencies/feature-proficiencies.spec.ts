import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting, HttpTestingController } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { FeatureProficiencies } from './feature-proficiencies';
import { FeatureDefinitionManager } from '../../feature-definition-manager';
import { ReferenceFeatureEditorApiService } from '@core/services/reference-feature-editor-api.service';
import { of } from 'rxjs';

const base = '/api/reference/custom/feature-languages';
const language = {id: 5, name: 'Elfique', slug: 'elvish', category: 'STANDARD'};
const rule = {id: 8, label: 'Langue', choiceCount: 1, options: [language]};
function setup() {
  TestBed.configureTestingModule({imports: [FeatureProficiencies], providers: [provideHttpClient(), provideHttpClientTesting()]});
  const editor: any = {
    selectedFeatureId: signal<number | null>(1), contextReadOnly: false, proficiencyFeatureId: 1,
    proficiencyBusy: signal(false), proficiencyMessage: signal(''), proficiencyRules: signal([]),
    proficiencyTypes: signal(['ARMOR', 'SKILL']), proficiencyType: signal('SKILL'), filteredProficiencies: signal([]),
    proficiencyRuleId: null, proficiencyLabel: '', proficiencyCount: 1, proficiencyOptionIds: [],
    loadProficiencyRule: vi.fn(), saveProficiency: vi.fn(), deleteProficiency: vi.fn(),
    setProficiencyType(type: string) { this.proficiencyType.set(type); }, toggleProficiency: vi.fn(),
  };
  const fixture = TestBed.createComponent(FeatureProficiencies);
  fixture.componentRef.setInput('editor', editor);
  fixture.detectChanges();
  const http = TestBed.inject(HttpTestingController);
  const component = fixture.componentInstance as any;
  return {fixture, editor, http, component};
}
afterEach(() => { try { TestBed.inject(HttpTestingController).verify(); } finally { TestBed.resetTestingModule(); } });

describe('Unified proficiency and language editor', () => {
  it('renders cards, saves from the modal and restores the language card on a fresh component load', () => {
    const {fixture, editor, http, component} = setup();
    const armor = {id: 4, name: 'Armure légère', type: 'ARMOR'};
    editor.proficiencyRules.set([{id: 8, label: 'Protection', choiceCount: 0, options: [armor]}]);
    http.expectOne(`${base}/definitions`).flush({definitions: [language]});
    http.expectOne(`${base}/1`).flush({rules: []}); fixture.detectChanges();
    const dialog = fixture.nativeElement.querySelector('dialog');
    dialog.showModal = vi.fn(() => dialog.setAttribute('open', ''));
    dialog.close = vi.fn(() => dialog.removeAttribute('open'));
    expect(dialog.open).toBe(false);
    expect(fixture.nativeElement.querySelector('article').textContent).toContain('Automatique');
    component.openRule(dialog); component.changeCategory('LANGUAGE');
    component.label = 'Langue'; component.count = 1; component.toggleOption(5, true);
    component.saveRule();
    http.expectOne(`${base}/1`).flush({rule});
    expect(dialog.open).toBe(true);
    http.expectOne(`${base}/1`).flush({rules: [rule]}); fixture.detectChanges();
    expect(dialog.open).toBe(false);
    expect(fixture.nativeElement.querySelectorAll('article')).toHaveLength(2);
    expect(fixture.nativeElement.querySelectorAll('article')[1].textContent).toContain('Elfique');
    component.openRule(dialog, 'language:8');
    expect(component.label).toBe('Langue');
    component.label = 'Modification annulée'; component.closeRule(); fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('article')[1].textContent).not.toContain('Modification annulée');
    fixture.destroy();
    const reloaded = TestBed.createComponent(FeatureProficiencies);
    reloaded.componentRef.setInput('editor', editor); reloaded.detectChanges();
    http.expectOne(`${base}/definitions`).flush({definitions: [language]});
    http.expectOne(`${base}/1`).flush({rules: [rule]}); reloaded.detectChanges();
    expect(reloaded.nativeElement.querySelectorAll('article')).toHaveLength(2);
    expect(reloaded.nativeElement.querySelectorAll('article')[1].textContent).toContain('Langues');
    http.expectNone(`${base}/1`);
  });

  it('defaults to SKILL and refreshes saved proficiencies without reloading definitions or resetting the category', () => {
    TestBed.configureTestingModule({imports: [FeatureDefinitionManager], providers: [provideHttpClient(), provideHttpClientTesting()]});
    TestBed.overrideComponent(FeatureDefinitionManager, {set: {providers: [{provide: ReferenceFeatureEditorApiService, useValue: {
      getFeatures: () => of({features: [], activationTypes: []}), getResources: () => of({resources: []}),
    }}]}});
    const component = TestBed.createComponent(FeatureDefinitionManager).componentInstance as any;
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/campaigns').flush({campaigns: []});
    const proficiencyBase = '/api/reference/custom/feature-proficiencies';
    const armor = {id: 4, name: 'Armure', slug: 'armor', type: 'ARMOR'};
    component.editProficiencies(1);
    http.expectOne(`${proficiencyBase}/definitions`).flush({definitions: [armor, {id: 6, type: 'SKILL'}]});
    http.expectOne(`${proficiencyBase}/1`).flush({rules: []});
    expect(component.proficiencyType()).toBe('SKILL');
    component.setProficiencyType('ARMOR'); component.proficiencyLabel = 'Armure'; component.toggleProficiency(4, true);
    component.saveProficiency(); http.expectOne(`${proficiencyBase}/1`).flush({rule: {id: 9}});
    http.expectOne(`${proficiencyBase}/1`).flush({rules: [{id: 9, label: 'Armure', choiceCount: 1, options: [armor]}]});
    expect(component.proficiencyType()).toBe('ARMOR');
    http.expectNone(`${proficiencyBase}/definitions`);
    component.loadProficiencyRule(9); component.deleteProficiency();
    expect(component.proficiencyBusy()).toBe(true);
    http.expectOne(`${proficiencyBase}/1/9`).flush(null);
    expect(component.proficiencyRules()).toEqual([]); expect(component.proficiencyBusy()).toBe(false);
  });

  it('does not reload on responses or category changes and keeps the form enabled', async () => {
    const {fixture, http, component} = setup();
    http.expectOne(`${base}/definitions`).flush({definitions: [language]});
    http.expectOne(`${base}/1`).flush({rules: [rule]});
    fixture.detectChanges();
    component.changeCategory('LANGUAGE');
    fixture.detectChanges(); await fixture.whenStable();
    expect(component.category).toBe('LANGUAGE');
    expect(fixture.nativeElement.querySelector('fieldset').disabled).toBe(false);
    expect(fixture.nativeElement.textContent).toContain('Compétences');
    expect(fixture.nativeElement.textContent).toContain('Armures');
    http.expectNone(`${base}/1`);
    http.expectNone(`${base}/definitions`);
    component.selectRule('language:8');
    expect(component.label).toBe('Langue');
    expect(component.optionIds).toEqual([5]);
    component.selectRule(null);
    expect(component.ruleSelection).toBeNull();
    expect(component.category).toBe('LANGUAGE');
  });

  it('cancels the previous feature load and reuses the catalogue', () => {
    const {fixture, editor, http} = setup();
    const old = http.expectOne(`${base}/1`);
    http.expectOne(`${base}/definitions`).flush({definitions: [language]});
    editor.selectedFeatureId.set(2); fixture.detectChanges();
    expect(old.cancelled).toBe(true);
    http.expectOne(`${base}/2`).flush({rules: []});
    fixture.detectChanges();
    http.expectNone(`${base}/definitions`);
  });

  it('creates, edits and deletes languages through the shared controls', () => {
    const {fixture, http, component, editor} = setup();
    http.expectOne(`${base}/1`).flush({rules: []});
    http.expectOne(`${base}/definitions`).flush({definitions: [language]});
    fixture.detectChanges(); component.changeCategory('LANGUAGE');
    component.label = 'Langue'; component.count = 1; component.toggleOption(5, true); component.saveRule();
    const create = http.expectOne(`${base}/1`);
    expect(create.request.body).toEqual({label: 'Langue', choiceCount: 1, optionIds: [5]});
    create.flush({rule}); http.expectOne(`${base}/1`).flush({rules: [rule]});
    fixture.detectChanges(); expect(component.category).toBe('LANGUAGE');
    component.selectRule('language:8'); component.label = 'Modifiée'; component.saveRule();
    const edit = http.expectOne(`${base}/1`); expect(edit.request.body.id).toBe(8);
    edit.flush({rule}); http.expectOne(`${base}/1`).flush({rules: [rule]});
    component.selectRule('language:8'); component.deleteRule();
    const remove = http.expectOne(`${base}/1/8`); expect(remove.request.method).toBe('DELETE'); remove.flush(null);
    expect(component.languageRules()).toEqual([]);
    component.changeCategory('SKILL'); component.saveRule(); component.deleteRule();
    expect(editor.saveProficiency).toHaveBeenCalledOnce(); expect(editor.deleteProficiency).toHaveBeenCalledOnce();
  });

  it('recovers from loading and deletion errors without losing selection', () => {
    const {fixture, http, component} = setup();
    http.expectOne(`${base}/definitions`).flush({definitions: [language]});
    http.expectOne(`${base}/1`).flush({rules: [rule]}); fixture.detectChanges();
    component.selectRule('language:8'); component.deleteRule();
    http.expectOne(`${base}/1/8`).flush({detail: 'Règle utilisée'}, {status: 409, statusText: 'Conflict'});
    fixture.detectChanges();
    expect(component.ruleSelection).toBe('language:8'); expect(component.languageBusy()).toBe(false);
    expect(component.languageMessage()).toBe('Règle utilisée');
  });
});
