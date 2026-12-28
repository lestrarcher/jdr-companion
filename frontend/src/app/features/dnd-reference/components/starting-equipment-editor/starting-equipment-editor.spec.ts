import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { StartingEquipmentEditor } from './starting-equipment-editor';
import { EquipmentConfiguration, EquipmentEditorCatalogue, newEntry, toDraft } from './starting-equipment-editor.model';

const official: EquipmentConfiguration = {
  id: 8, importKey: 'fixture-official', sourceType: 'class', sourceId: 1, revision: 'official',
  entries: [{ key: 'torch', type: 'item', itemId: 3, quantity: 2 }],
  groups: [], trinkets: [],
};
const data: EquipmentEditorCatalogue = {
  sources: [{ id: 1, type: 'class', name: 'Classe test', origin: 'OFFICIAL' }, { id: 2, type: 'background', name: 'Vagabond test', origin: 'CUSTOM' }],
  items: [{ id: 3, name: 'Torche', origin: 'OFFICIAL', category: 'gear', englishName: 'Torch', importKey: 'torch' }],
  packs: [{ id: 4, name: 'Sac test', origin: 'OFFICIAL', items: [{ itemId: 3, quantity: 5 }] }],
  tables: [{ id: 5, name: 'Babioles classiques', origin: 'OFFICIAL', dieSides: 100, ready: true }, { id: 6, name: 'Brouillon', origin: 'OFFICIAL', dieSides: 100, ready: false }],
  campaigns: [{ id: 7, name: 'Campagne test' }],
  configurations: [],
};

describe('Starting equipment reference editor', () => {
  let fixture: ComponentFixture<StartingEquipmentEditor>;
  let http: HttpTestingController;
  let element: HTMLElement;

  async function render(origin: 'OFFICIAL' | 'CUSTOM' = 'CUSTOM', catalogue = data) {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting(), { provide: REFERENCE_VIEW_ORIGIN, useValue: origin }],
    });
    fixture = TestBed.createComponent(StartingEquipmentEditor);
    http = TestBed.inject(HttpTestingController);
    element = fixture.nativeElement;
    fixture.detectChanges();
    http.expectOne(`/api/reference/${origin === 'OFFICIAL' ? 'official' : 'custom'}/starting-equipment/editor`).flush(catalogue);
    await refresh();
  }
  async function refresh() { fixture.detectChanges(); await fixture.whenStable(); fixture.detectChanges(); }
  function button(label: string): HTMLButtonElement {
    const found = Array.from(element.querySelectorAll<HTMLButtonElement>('button')).find(b => b.textContent?.trim() === label);
    if (!found) throw new Error('Bouton absent : ' + label);
    return found;
  }
  async function select(selector: string, value: string) {
    const node = element.querySelector<HTMLSelectElement>(selector)!;
    node.value = value;
    node.dispatchEvent(new Event('change'));
    await refresh();
  }
  async function chooseClass() { await select('select[aria-label="Source d’équipement"]', '1'); }

  afterEach(() => {
    http?.verify();
    fixture?.destroy();
    vi.restoreAllMocks();
    TestBed.resetTestingModule();
  });

  it('creates a personal configuration with an item and a trinket rule', async () => {
    await render();
    await chooseClass();
    expect(button('Enregistrer').disabled).toBe(true);
    button('+ Ajouter un équipement').click();
    await refresh();
    await select('select[aria-label="Objet accordé"]', '3');
    button('+ Ajouter une règle').click();
    await refresh();
    const tables = element.querySelector<HTMLSelectElement>('select[aria-label="Table de babioles"]')!;
    expect(tables.textContent).toContain('Babioles classiques');
    expect(tables.textContent).not.toContain('Brouillon');
    await select('select[aria-label="Table de babioles"]', '5');
    button('Enregistrer').click();
    const request = http.expectOne('/api/reference/custom/starting-equipment/editor');
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toMatchObject({
      sourceType: 'class', sourceId: 1, revision: null, groups: [],
      entries: [{ type: 'item', itemId: 3, quantity: 1 }],
      trinkets: [{ tableId: 5, selectionCount: 1, allowDuplicates: false, mode: 'choose-or-roll' }],
    });
    request.flush({ configuration: { ...request.request.body, id: 21, importKey: 'custom-start-class-1', revision: 'saved' } });
    await refresh();
    expect(element.textContent).toContain('Configuration enregistrée.');
    expect(button('Enregistrer').disabled).toBe(true);
    expect(fixture.componentInstance.canDiscard()).toBe(true);
  });

  it('keeps unsaved data after a conflict and protects against discarding it', async () => {
    await render('CUSTOM', { ...data, configurations: [{ ...official, revision: 'original' }] });
    await chooseClass();
    button('+ Ajouter un équipement').click();
    await refresh();
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    expect(fixture.componentInstance.canDiscard()).toBe(false);
    expect(confirm).toHaveBeenCalled();
    button('Enregistrer').click();
    const request = http.expectOne('/api/reference/custom/starting-equipment/editor');
    expect(request.request.body.revision).toBe('original');
    request.flush({ message: 'Configuration modifiée depuis son chargement.' }, { status: 409, statusText: 'Conflict' });
    await refresh();
    expect(element.textContent).toContain('Configuration modifiée depuis son chargement.');
    expect(element.querySelectorAll('.entry-card')).toHaveLength(2);
    expect(button('Enregistrer').disabled).toBe(false);
  });

  it('consults official definitions without mutation controls', async () => {
    await render('OFFICIAL', { ...data, configurations: [official] });
    await chooseClass();
    expect(element.textContent).toContain('Torche');
    expect(element.querySelector<HTMLFieldSetElement>('.definition-panel')?.disabled).toBe(true);
    expect(Array.from(element.querySelectorAll('button')).map(b => b.textContent)).not.toContain('Enregistrer');
    expect(element.textContent).not.toContain('+ Ajouter un équipement');
    http.expectNone(request => request.method !== 'GET');
  });

  it('loads the selected campaign explicitly', async () => {
    await render();
    const campaign = element.querySelector<HTMLSelectElement>('.source-panel select')!;
    campaign.selectedIndex = 1;
    campaign.dispatchEvent(new Event('change'));
    const request = http.expectOne(req => req.url === '/api/reference/custom/starting-equipment/editor' && req.params.get('campaignId') === '7');
    request.flush(data);
    await refresh();
  });

  it('clone drafts without mutating catalogue rows and reset fields on entry type change', () => {
    const draft = toDraft('class', 1, official);
    draft.entries[0] = newEntry('currency', draft.entries[0].key);
    expect(draft.entries[0]).toEqual({ key: 'torch', type: 'currency', amountCopper: 100 });
    expect(official.entries[0]).toEqual({ key: 'torch', type: 'item', itemId: 3, quantity: 2 });
  });
});
