import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { CharacterFeatureSummary } from '@core/services/character-api.service';
import { PlayerTurn } from './player-turn';

const ruse: CharacterFeatureSummary = {
  id: 1, slug: 'cunning-action', name: 'Ruse', description: null, activationType: 'bonus_action',
  visible: true, custom: false, sourceType: 'progression', sourceId: 1, sourceName: 'Roublard',
  unlockLevel: 2, displayOrder: 0, resource: null,
  commonActionGrants: {hideParent: true, grants: [
    {action: 'dash', section: 'bonus', cost: 0, condition: '', effect: ''},
    {action: 'disengage', section: 'bonus', cost: 0, condition: '', effect: ''},
    {action: 'hide', section: 'bonus', cost: 0, condition: '', effect: ''},
  ]},
};

describe('Common actions in the player turn', () => {
  afterEach(() => {
    TestBed.inject(HttpTestingController).verify();
    TestBed.resetTestingModule();
  });
  function setup() {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    const f = TestBed.createComponent(PlayerTurn);
    f.componentRef.setInput('abilities', []);
    f.componentRef.setInput('movement', null);
    f.componentRef.setInput('features', [ruse]);
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/public/reference/common-action-icons').flush({items: [
      {key: 'bonus-dash', name: 'Foncer (action bonus)', group: 'Action bonus', iconId: 42, iconName: 'Foncer', iconUrl: '/api/reference/icons/image/bonus-dash.webp'},
    ]});
    f.detectChanges();
    return f;
  }
  it('shows the normal action and independent bonus options granted by Ruse', () => {
    const f = setup();
    const host = f.nativeElement as HTMLElement;
    const cards = (kind: string) => Array.from(host.querySelectorAll<HTMLButtonElement>(`[data-kind="${kind}"] .turn-card`));
    const label = (card: HTMLButtonElement) => card.textContent?.trim();
    expect(cards('action').map(label)).toContain('Foncer');
    expect(cards('bonus').map(label)).toEqual(['Combat à deux armes', 'Boire une potion', 'Bousculade', 'Foncer', 'Se désengager', 'Se cacher']);
    const dash = cards('bonus').find(card => label(card) === 'Foncer')!;
    expect(dash.querySelector('img')?.getAttribute('src')).toBe('/api/reference/icons/image/bonus-dash.webp');
    const dialog = host.querySelector('dialog')!;
    dialog.showModal = vi.fn();
    dash.click();
    f.detectChanges();
    expect(dialog.textContent).toContain('Disponible grâce à Ruse');
    f.componentRef.setInput('features', []);
    f.detectChanges();
    expect(cards('bonus').map(label)).toEqual(['Combat à deux armes', 'Boire une potion', 'Bousculade']);
  });
  it('uses the linked counter once and refuses an exhausted or read-only grant', () => {
    const f = setup();
    const host = f.nativeElement as HTMLElement;
    const monk: CharacterFeatureSummary = {
      ...ruse, id: 2, name: 'Pas du vent', resource: {id: 3, slug:'ki-points', name:'Ki'},
      commonActionGrants: {hideParent:true, grants:[{action:'dash', section:'bonus', cost:1, condition:'', effect:'Saut doublé'}]},
    };
    f.componentRef.setInput('features', [monk]);
    f.componentRef.setInput('readonly', false);
    f.componentRef.setInput('resources', [{id:'ki-points', name:'Ki', currentValue:1, maximumValue:2, consumptionType:'counter'}]);
    const changes: unknown[] = [];
    f.componentInstance.resourceChanged.subscribe(event => changes.push(event));
    f.detectChanges();
    const dash = Array.from(host.querySelectorAll<HTMLButtonElement>('[data-kind="bonus"] .turn-card')).find(card => card.textContent?.includes('Foncer'))!;
    const dialog = host.querySelector('dialog')!;
    dialog.showModal = vi.fn(); dialog.close = vi.fn();
    dash.click(); f.detectChanges();
    const spend = host.querySelector<HTMLButtonElement>('.grant-spend')!;
    expect(spend.disabled).toBe(false);
    f.componentRef.setInput('readonly', true); f.detectChanges();
    expect(spend.disabled).toBe(true);
    f.componentRef.setInput('readonly', false);
    f.componentRef.setInput('resources', [{id:'ki-points', name:'Ki', currentValue:0, maximumValue:2, consumptionType:'counter'}]); f.detectChanges();
    expect(spend.disabled).toBe(true);
    f.componentRef.setInput('resources', [{id:'ki-points', name:'Ki', currentValue:1, maximumValue:2, consumptionType:'counter'}]); f.detectChanges();
    spend.click(); spend.click();
    expect(changes).toEqual([{resourceId:'ki-points', change:-1}]);
  });

  it('loads only potions on opening, confirms once, and updates quantities from the server', () => {
    const f = setup();
    const host = f.nativeElement as HTMLElement;
    const http = TestBed.inject(HttpTestingController);
    const url = '/api/public/characters/token/magic-items';
    f.componentRef.setInput('accessToken', 'token');
    f.componentRef.setInput('readonly', false);
    f.detectChanges();
    http.expectNone(url);
    const drink = Array.from(host.querySelectorAll<HTMLButtonElement>('[data-kind="bonus"] .turn-card')).find(card => card.textContent?.trim() === 'Boire une potion')!;
    const dialog = host.querySelector('dialog')!;
    dialog.showModal = vi.fn();
    drink.click();
    f.detectChanges();
    const potion = {id: 42, quantity: 2, magicItem: {name: 'Potion de soins', category: 'potion', description: 'Soin manuel'}};
    const scroll = {id: 43, quantity: 1, magicItem: {name: 'Parchemin', category: 'scroll'}};
    http.expectOne(url).flush({ownedItems: [potion, scroll]});
    f.detectChanges();
    expect(dialog.textContent).toContain('Potion de soins');
    expect(dialog.textContent).not.toContain('Parchemin');
    const changed = vi.fn();
    f.componentInstance.chargesChanged.subscribe(changed);
    const choose = dialog.querySelector<HTMLButtonElement>('.potion-choice button')!;
    choose.click(); f.detectChanges();
    http.expectNone(url + '/42');
    const confirm = Array.from(dialog.querySelectorAll<HTMLButtonElement>('.potion-buttons button'))[0];
    f.componentRef.setInput('readonly', true); f.detectChanges();
    expect(confirm.disabled).toBe(true);
    f.componentRef.setInput('readonly', false); f.detectChanges();
    confirm.click(); confirm.click();
    const request = http.expectOne(url + '/42');
    expect(request.request.method).toBe('PATCH');
    expect(request.request.body).toEqual({consume:true});
    request.flush({ownedItems: [{...potion, quantity:1}, scroll]});
    f.detectChanges();
    expect(dialog.textContent).toContain('Quantité : 1');
    expect(dialog.textContent).toContain('consommé');
    expect(changed).toHaveBeenCalledTimes(1);
  });

  it('shows a house-rule shove without changing the regular Attack dialog', () => {
    const f = setup();
    const host = f.nativeElement as HTMLElement;
    const shove = Array.from(host.querySelectorAll<HTMLButtonElement>('[data-kind="bonus"] .turn-card')).find(card => card.textContent?.trim() === 'Bousculade')!;
    const dialog = host.querySelector('dialog')!;
    dialog.showModal = vi.fn();
    shove.click(); f.detectChanges();
    expect(dialog.textContent).toContain('Règle maison');
    expect(dialog.textContent).toContain('Athlétisme');
    expect(f.componentInstance.attackRows().find(row=>row.id === 'turn-shove')?.damage).toContain('À terre');
  });

});
