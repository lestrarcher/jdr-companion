import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { FeatureModifiers } from '../../../components/feature-definition-manager/components/feature-modifiers/feature-modifiers';
import { ItemRollModifiers } from './item-roll-modifiers';
import type { RollModifierDefinition } from '@core/services/legacy-character-feature-api.service';

const abilities = ['strength', 'dexterity', 'constitution', 'intelligence', 'wisdom', 'charisma'].map(value => ({value, label: value}));
const scopes = {skills: [{value:'insight',label:'Intuition'}], abilities};
const protection = {key:'roll-1', type:'saving-throw-bonus', scope:'wisdom', value:1} satisfies RollModifierDefinition;

afterEach(() => {
  TestBed.inject(HttpTestingController).verify();
  TestBed.resetTestingModule();
});

function setup(campaignId: number | null, modifiers: RollModifierDefinition[] = []) {
  TestBed.configureTestingModule({providers:[provideHttpClient(), provideHttpClientTesting()]});
  const fixture = TestBed.createComponent(ItemRollModifiers);
  fixture.componentRef.setInput('item', {id: 42, campaignId, equippable: true});
  fixture.componentRef.setInput('modifiers', modifiers);
  fixture.componentRef.setInput('scopes', scopes);
  fixture.detectChanges();
  const http = TestBed.inject(HttpTestingController);
  const component = fixture.componentInstance;
  const click = async (label: string) => {
    const button = (Array.from(fixture.nativeElement.querySelectorAll('button')) as HTMLButtonElement[]).find(b => b.textContent?.trim() === label);
    expect(button).toBeDefined();
    button!.click();
    await fixture.whenStable();
    fixture.detectChanges();
  };
  return {fixture, http, component, click};
}

describe('Item roll modifiers', () => {
  it.each([null, 8])('bulk-adds all six saving throws and saves the correct item endpoint (campaign %s)', async campaignId => {
    const {fixture, http, component, click} = setup(campaignId);
    const saved = vi.fn();
    component.saved.subscribe(saved);
    await click('Gérer les bonus');
    const child = fixture.debugElement.query(By.directive(FeatureModifiers)).componentInstance as FeatureModifiers;
    const dialog = fixture.nativeElement.querySelector('dialog') as HTMLDialogElement;
    dialog.showModal = vi.fn(); dialog.close = vi.fn();
    await click('Ajouter');
    child.category = 'saving-throw'; child.changeCategory();
    expect(child.targets[0].label).toBe('Tous les jets de sauvegarde');
    child.operation = 'bonus'; child.draft!.value = 1;
    await click('Valider');
    expect(child.editor().rollModifiers.map(row => row.scope)).toEqual(abilities.map(a => a.value));
    expect(new Set(child.editor().rollModifiers.map(row => row.key)).size).toBe(6);
    await click('Enregistrer les bonus');
    const request = http.expectOne(campaignId === null ? '/api/dnd/items/42/roll-modifiers' : '/api/campaigns/8/magic-items/42/roll-modifiers');
    expect(request.request.method).toBe('PUT');
    expect(request.request.body.rollModifiers).toEqual(abilities.map((a,i) => ({key:`roll-${i+1}`,type:'saving-throw-bonus',scope:a.value,value:1})));
    const result = {id:42,rollModifiers:request.request.body.rollModifiers};
    request.flush(result);
    fixture.componentRef.setInput('modifiers', result.rollModifiers);
    fixture.detectChanges();
    expect(saved).toHaveBeenCalledWith(result);
    expect(fixture.nativeElement.textContent).toContain('Bonus enregistrés.');
    expect(fixture.nativeElement.textContent).toContain('JdS de wisdom — Bonus +1');
    fixture.destroy();
  });

  it('keeps the original configuration when cancelling and preserves the draft on rejection', async () => {
    const original = [protection];
    const {fixture,http,click} = setup(null, original);
    await click('Gérer les bonus'); await click('Supprimer'); await click('Annuler');
    expect(original).toEqual([protection]);
    http.expectNone(() => true);
    await click('Gérer les bonus'); await click('Supprimer'); await click('Enregistrer les bonus');
    const request = http.expectOne('/api/dnd/items/42/roll-modifiers');
    expect(request.request.body).toEqual({rollModifiers:[]});
    request.flush({message:'Refus'}, {status:422,statusText:'Unprocessable Entity'});
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('Refus');
    expect(fixture.nativeElement.textContent).toContain('Aucun modificateur configuré.');
    await click('Enregistrer les bonus');
    http.expectOne('/api/dnd/items/42/roll-modifiers').flush({id:42,rollModifiers:[]});
    fixture.destroy();
  });

  it('rejects overlapping bulk entries and preserves existing modifiers', async () => {
    const {fixture,click} = setup(null, [protection]);
    await click('Gérer les bonus');
    const child = fixture.debugElement.query(By.directive(FeatureModifiers)).componentInstance as FeatureModifiers;
    const dialog = {showModal:vi.fn(),close:vi.fn()} as unknown as HTMLDialogElement;
    child.open(dialog); child.category = 'saving-throw'; child.changeCategory(); child.operation = 'bonus'; child.draft!.value = 1;
    child.save(dialog);
    expect(child.error).toContain('déjà');
    expect(child.editor().rollModifiers).toEqual([protection]);
    fixture.destroy();
  });
});
