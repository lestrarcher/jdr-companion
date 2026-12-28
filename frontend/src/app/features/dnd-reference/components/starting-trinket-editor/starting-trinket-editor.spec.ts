import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { StartingTrinketEditor } from './starting-trinket-editor';
import { filterTrinkets, firstUncovered, tableProblem, toTrinketDraft, TrinketCatalogue, TrinketTable } from './starting-trinket-editor.model';

const table: TrinketTable = {
  id: 5, revision: 'original', importKey: 'fixture-table', campaignId: null,
  name: 'Table test', sourceReference: null, dieSides: 100, ready: true, usageCount: null,
  entries: [
    { key: 'first', from: 1, to: 49, name: 'Épingle', description: null },
    { key: 'second', from: 50, to: 100, name: 'Caillou', description: null },
  ],
};

describe('Trinket table helpers', () => {
  it('finds numbered ranges, d100 zero and accent-insensitive text', () => {
    const draft = toTrinketDraft(table);
    draft.entries.reverse();
    expect(filterTrinkets(draft, '').map(e => e.key)).toEqual(['first', 'second']);
    expect(filterTrinkets(draft, '03').map(e => e.key)).toEqual(['first']);
    expect(filterTrinkets(draft, '00').map(e => e.key)).toEqual(['second']);
    expect(filterTrinkets(draft, 'epingle').map(e => e.key)).toEqual(['first']);
    expect(filterTrinkets(draft, '101')).toEqual([]);
  });

  it('requires complete, disjoint ranges except for unused empty drafts', () => {
    const draft = toTrinketDraft(table);
    expect(tableProblem(draft)).toBeNull();
    draft.entries[0]!.to = 48;
    expect(firstUncovered(draft)).toBe(49);
    expect(tableProblem(draft)).toContain('49');
    draft.entries[0]!.to = 50;
    expect(tableProblem(draft)).toContain('chevauchent');
    draft.entries = [];
    expect(tableProblem(draft)).toBeNull();
    expect(tableProblem(draft, 1)).toContain('utilisée');
  });
});

describe('Starting trinket reference editor', () => {
  let fixture: ComponentFixture<StartingTrinketEditor>;
  let http: HttpTestingController;
  let element: HTMLElement;
  const customUrl = '/api/reference/custom/starting-trinkets/editor';

  async function render(origin: 'OFFICIAL' | 'CUSTOM', catalogue: TrinketCatalogue) {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: REFERENCE_VIEW_ORIGIN, useValue: origin }],
    });
    fixture = TestBed.createComponent(StartingTrinketEditor);
    http = TestBed.inject(HttpTestingController);
    element = fixture.nativeElement;
    fixture.detectChanges();
    http.expectOne(origin === 'OFFICIAL' ? '/api/reference/official/starting-trinkets/editor' : customUrl).flush(catalogue);
    await refresh();
  }
  async function refresh() { fixture.detectChanges(); await fixture.whenStable(); fixture.detectChanges(); }
  function button(label: string): HTMLButtonElement {
    const found = Array.from(element.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent?.trim() === label);
    if (!found) throw new Error('Bouton absent : ' + label);
    return found;
  }
  async function input(node: HTMLInputElement, value: string) {
    node.value = value;
    node.dispatchEvent(new Event('input'));
    await refresh();
  }
  afterEach(() => {
    http?.verify();
    fixture?.destroy();
    vi.restoreAllMocks();
    TestBed.resetTestingModule();
  });

  it('shows official tables in readonly mode and searches by roll', async () => {
    await render('OFFICIAL', { tables: [table], campaigns: [] });
    expect(element.querySelectorAll('.result-row')).toHaveLength(2);
    expect(element.textContent).not.toContain('Nouvelle table');
    expect(element.textContent).not.toContain('Enregistrer la table');
    await input(element.querySelector<HTMLInputElement>('input[type=search]')!, '00');
    expect(element.querySelectorAll('.result-row')).toHaveLength(1);
    expect(element.querySelector('.result-row')?.textContent).toContain('Caillou');
  });

  it('creates a personal d2 table with two generated entries', async () => {
    await render('CUSTOM', { tables: [], campaigns: [] });
    button('+ Nouvelle table').click();
    await refresh();
    await input(element.querySelector<HTMLInputElement>('input[placeholder="Babioles des Brumes"]')!, 'Babioles test');
    await input(element.querySelector<HTMLInputElement>('input[type=number]')!, '2');
    button('Générer une entrée par face').click();
    await refresh();
    expect(button('Enregistrer la table').disabled).toBe(true);
    const entries = element.querySelectorAll<HTMLInputElement>('.entry-text input');
    expect(entries).toHaveLength(2);
    await input(entries[0]!, 'Fil');
    await input(entries[1]!, 'Caillou');
    expect(button('Enregistrer la table').disabled).toBe(false);
    button('Enregistrer la table').click();
    const req = http.expectOne(customUrl);
    expect(req.request.method).toBe('PUT');
    expect(req.request.body).toMatchObject({
      id: null, revision: null, campaignId: null, name: 'Babioles test', dieSides: 2,
      entries: [{ from: 1, to: 1, name: 'Fil' }, { from: 2, to: 2, name: 'Caillou' }],
    });
    req.flush({ table: { ...req.request.body, id: 12, importKey: 'fixture-created', revision: 'saved', ready: true, usageCount: 0 } });
    await refresh();
    expect(element.textContent).toContain('Table enregistrée');
    expect(button('Enregistrer la table').disabled).toBe(true);
    expect(fixture.componentInstance.canDiscard()).toBe(true);
  });

  it('protects used tables and keeps the draft after a server conflict', async () => {
    await render('CUSTOM', { tables: [{ ...table, usageCount: 1 }], campaigns: [] });
    expect(button('Supprimer la table').disabled).toBe(true);
    await input(element.querySelector<HTMLInputElement>('input[placeholder="Babioles des Brumes"]')!, 'Nouveau nom');
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
    button('Enregistrer la table').click();
    expect(confirm).toHaveBeenCalled();
    const req = http.expectOne(customUrl);
    expect(req.request.body.revision).toBe('original');
    req.flush({ message: 'Table modifiée depuis son chargement.' }, { status: 409, statusText: 'Conflict' });
    await refresh();
    expect(element.textContent).toContain('Table modifiée depuis son chargement.');
    expect(button('Enregistrer la table').disabled).toBe(false);
    confirm.mockReturnValue(false);
    expect(fixture.componentInstance.canDiscard()).toBe(false);
  });
});
