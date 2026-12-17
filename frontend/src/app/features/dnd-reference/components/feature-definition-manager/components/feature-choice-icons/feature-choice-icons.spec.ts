import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { FeatureChoiceIcons } from './feature-choice-icons';

const icon = {id: 7, name: 'Feu', category: 'feature', url: '/icons/fire.png'};
const other = {...icon, id: 8, name: 'Froid'};
const options = [
  {key: 'a', name: 'Rouge', groupKey: 'one', groupName: 'Ascendance'},
  {key: 'b', name: 'Blanc', groupKey: 'one', groupName: 'Ascendance'},
  {key: 'c', name: 'Argent', groupKey: 'two', groupName: 'Ascendance'},
];
const empty = {options, mappings: []};
const mapped = {options, mappings: [{optionKey: 'a', iconId: 7, icon}]};
const url = (id = 1) => `/api/reference/features/${id}/choice-icons`;
function setup(id: number | null = 1, readOnly = false) {
  TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
  const fixture = TestBed.createComponent(FeatureChoiceIcons);
  fixture.componentRef.setInput('featureId', id);
  fixture.componentRef.setInput('readOnly', readOnly);
  fixture.detectChanges();
  return {fixture, editor: fixture.componentInstance, http: TestBed.inject(HttpTestingController)};
}
afterEach(() => {
  TestBed.inject(HttpTestingController).verify();
  TestBed.resetTestingModule();
  vi.restoreAllMocks();
});
describe('FeatureChoiceIcons', () => {
  it('does not request unsaved features', () => {
    const {http, editor} = setup(null);
    http.expectNone(url());
    expect(editor.loading()).toBe(false);
    expect(editor.data()).toBeNull();
  });
  it('loads mappings, distinguishes homonymous groups and filters unmapped options', () => {
    const {http, editor} = setup();
    expect(editor.loading()).toBe(true);
    http.expectOne(url()).flush(mapped);
    expect(editor.loading()).toBe(false);
    expect(editor.adding()).toBe(false);
    expect(editor.groups()).toEqual([['one', 'Ascendance'], ['two', 'Ascendance']]);
    expect(editor.groupLabel('one', 'Ascendance')).toBe('Ascendance — one');
    editor.filterGroup('one');
    expect(editor.available().map(o => o.key)).toEqual(['b']);
    editor.filterQuery(' BLANC ');
    expect(editor.available().map(o => o.key)).toEqual(['b']);
    editor.selectOption('b'); editor.draft.set(icon);
    editor.filterQuery('absent');
    expect(editor.available()).toEqual([]);
    expect(editor.option()).toBe(''); expect(editor.draft()).toBeNull();
  });
  it('renders compact cards grouped by stable keys, including unmatched mappings', () => {
    const {http, fixture} = setup();
    http.expectOne(url()).flush({options, mappings: [
      ...mapped.mappings,
      {optionKey: 'b', iconId: 7, icon},
      {optionKey: 'c', iconId: 7, icon},
      {optionKey: 'unknown', iconId: 7, icon},
    ]});
    fixture.detectChanges();
    const groups = fixture.nativeElement.querySelectorAll('.mapping-group');
    expect(groups.length).toBe(3);
    expect(groups[0].querySelector('h4').textContent).toBe('Ascendance — one');
    expect(groups[0].querySelectorAll('.mapping').length).toBe(2);
    expect(groups[1].querySelector('h4').textContent).toBe('Ascendance — two');
    expect(groups[2].textContent).toContain('unknown');
    expect(fixture.nativeElement.querySelectorAll('.current--compact').length).toBe(4);
  });
  it('renders post-rest options as individual cards and saves scoped associations independently', () => {
    const {http, fixture, editor} = setup();
    const groups = [{key: 'season', label: 'Saison', options: [
      {key: 'a', label: 'Printemps', iconId: null, icon: null},
      {key: 'b', label: 'Hiver', iconId: 7, icon},
    ]}];
    const supplied = {...empty, postRestGroups: groups};
    http.expectOne(url()).flush(supplied);
    fixture.detectChanges();
    const cards = fixture.nativeElement.querySelectorAll('.post-rest-group .mapping');
    expect(cards.length).toBe(2);
    expect(cards[0].textContent).toContain('Printemps');
    expect(cards[1].textContent).toContain('Hiver');
    editor.changePostRest('unknown', 'a', other);
    http.expectNone(url());
    editor.changePostRest('season', 'a', other);
    const req = http.expectOne(url());
    expect(req.request.body).toEqual({choiceKey: 'season', optionKey: 'a', iconId: 8});
    const updated = {...supplied, postRestGroups: [{...groups[0], options: [
      {...groups[0].options[0], iconId: 8, icon: other}, groups[0].options[1],
    ]}]};
    req.flush(updated);
    expect(editor.data()).toEqual(updated);
    vi.spyOn(window, 'confirm').mockReturnValue(true);
    editor.changePostRest('season', 'b', null);
    const remove = http.expectOne(url());
    expect(remove.request.body).toEqual({choiceKey: 'season', optionKey: 'b', iconId: null});
    remove.flush(supplied);
  });
  it('saves a named option description and level separately from the icon', () => {
    const {http, fixture, editor} = setup();
    const groups = [{key: 'season', label: 'Saison', options: [
      {key: 'a', label: 'Printemps', iconId: 7, icon, description: 'Ancien texte', minimumCharacterLevel: 3},
    ]}];
    const supplied = {...empty, postRestGroups: groups};
    http.expectOne(url()).flush(supplied);
    fixture.detectChanges();
    const card = fixture.nativeElement.querySelector('.post-rest-group .mapping');
    const description = card.querySelector('textarea') as HTMLTextAreaElement;
    const level = card.querySelector('input[type=number]') as HTMLInputElement;
    expect(description.value).toBe('Ancien texte');
    expect(level.valueAsNumber).toBe(3);
    editor.changePostRestDescription('season', 'a', 'Nouveau texte', 21);
    http.expectNone(url());
    expect(editor.error()).toContain('1 à 20');
    description.value = 'Nouveau texte';
    level.value = '4';
    card.querySelector('.save-post-rest-description').click();
    const request = http.expectOne(url());
    expect(request.request.body).toEqual({choiceKey:'season', optionKey:'a', description:'Nouveau texte', minimumCharacterLevel:4});
    const updated = {...supplied, postRestGroups: [{...groups[0], options: [
      {...groups[0].options[0], description:'Nouveau texte', minimumCharacterLevel:4},
    ]}]};
    request.flush(updated);
    expect(editor.data()).toEqual(updated);
    expect(editor.saving()).toBe(false);
  });
  it('blocks description writes in read-only mode', () => {
    const {http, fixture, editor} = setup(1, true);
    http.expectOne(url()).flush({...empty, postRestGroups: [{key:'season', label:'Saison',
      options:[{key:'a', label:'Printemps', iconId:7, icon, description:'Texte', minimumCharacterLevel:3}]}]});
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.post-rest-description textarea').disabled).toBe(true);
    editor.changePostRestDescription('season', 'a', 'Autre', 3);
    http.expectNone(url());
  });
  it('does not save post-rest icons in read-only mode', () => {
    const {http, editor} = setup(1, true);
    http.expectOne(url()).flush({...empty, postRestGroups: [{key: 'season', label: 'Saison',
      options: [{key: 'a', label: 'Printemps', iconId: null, icon: null}]}]});
    editor.changePostRest('season', 'a', other);
    http.expectNone(url());
  });
  it('adds once and uses the authoritative response', () => {
    const {http, editor} = setup();
    http.expectOne(url()).flush(empty);
    editor.adding.set(true); editor.selectOption('a'); editor.draft.set(icon);
    editor.add(); editor.add();
    const req = http.expectOne(url());
    expect(req.request.method).toBe('PUT');
    expect(req.request.body).toEqual({optionKey: 'a', iconId: 7});
    expect(editor.saving()).toBe(true);
    req.flush(mapped);
    expect(editor.data()).toEqual(mapped); expect(editor.adding()).toBe(false);
    expect(editor.saving()).toBe(false); expect(editor.draft()).toBeNull();
    editor.selectOption('a'); editor.draft.set(other); editor.add();
    http.expectNone(url());
  });
  it('modifies and removes only the selected mapping, with confirmation', () => {
    const {http, editor} = setup();
    http.expectOne(url()).flush(mapped);
    editor.change('a', other);
    const req = http.expectOne(url());
    expect(req.request.body).toEqual({optionKey: 'a', iconId: 8});
    const updated = {options, mappings: [{optionKey: 'a', iconId: 8, icon: other}]};
    req.flush(updated); expect(editor.data()).toEqual(updated);
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    editor.change('a', null); http.expectNone(url());
    confirm.mockReturnValue(true); editor.change('a', null);
    const remove = http.expectOne(url());
    expect(remove.request.body).toEqual({optionKey: 'a', iconId: null});
    remove.flush(empty); expect(editor.data()).toEqual(empty);
  });
  it('preserves mappings on write failure and blocks read-only writes', () => {
    const {http, editor, fixture} = setup();
    http.expectOne(url()).flush(mapped);
    editor.change('a', other);
    http.expectOne(url()).flush({}, {status: 403, statusText: 'Forbidden'});
    expect(editor.data()).toEqual(mapped); expect(editor.saving()).toBe(false);
    expect(editor.error()).toContain('Enregistrement impossible');
    fixture.componentRef.setInput('readOnly', true); fixture.detectChanges();
    editor.change('a', other); editor.selectOption('b'); editor.draft.set(icon); editor.add();
    http.expectNone(url());
    expect(fixture.nativeElement.textContent).toContain('Consultation uniquement');
  });
  it('allows retry after a load error and cancels stale reads', () => {
    const {http, editor, fixture} = setup();
    http.expectOne(url()).flush({}, {status: 500, statusText: 'Error'});
    expect(editor.error()).toContain('Impossible de charger');
    editor.retry.update(n => n + 1); fixture.detectChanges();
    const stale = http.expectOne(url());
    fixture.componentRef.setInput('featureId', 2); fixture.detectChanges();
    expect(stale.cancelled).toBe(true);
    http.expectOne(url(2)).flush(empty);
    expect(editor.data()).toEqual(empty); expect(editor.error()).toBe('');
  });
  it('ignores a late write response after changing feature', () => {
    const {http, editor, fixture} = setup();
    http.expectOne(url()).flush(mapped);
    editor.change('a', other); const stale = http.expectOne(url());
    fixture.componentRef.setInput('featureId', 2); fixture.detectChanges();
    http.expectOne(url(2)).flush(empty);
    stale.flush(mapped);
    expect(editor.data()).toEqual(empty); expect(editor.saving()).toBe(false);
    expect(editor.option()).toBe(''); expect(editor.adding()).toBe(false);
  });
});
