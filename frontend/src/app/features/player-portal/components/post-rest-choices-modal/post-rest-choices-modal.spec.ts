import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PostRestChoicesModal } from './post-rest-choices-modal';
import type { PostRestChoicesView } from '@core/services/character-session-state-api.service';

const url = '/api/public/characters/token/post-rest-choices';

function view(previous = true): PostRestChoicesView {
  return {
    pending: true, token: 'a'.repeat(64),
    states: [{ key: 'season', label: 'Saison', featureKey: 'fey-step', selected: previous ? 'winter' : null,
      options: [{ key: 'spring', label: 'Printemps' }, { key: 'winter', label: 'Hiver' }] }],
    proficiencies: [{ ruleId: 7, label: 'Transe', featureKey: 'trance', choiceCount: 2,
      selectedIds: previous ? [11, 12] : [], options: [
        { id: 11, slug: 'sword', name: 'Épée', type: 'WEAPON' },
        { id: 12, slug: 'tools', name: 'Outils', type: 'TOOL' },
        { id: 13, slug: 'flute', name: 'Flûte', type: 'TOOL' },
      ] }],
  };
}

function setup(initial: PostRestChoicesView) {
  TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
  const fixture = TestBed.createComponent(PostRestChoicesModal);
  fixture.componentRef.setInput('accessToken', 'token');
  const refreshed = vi.fn();
  fixture.componentInstance.refreshed.subscribe(refreshed);
  const http = TestBed.inject(HttpTestingController);
  fixture.detectChanges();
  http.expectOne({ method: 'GET', url }).flush(initial);
  fixture.detectChanges();
  const element: HTMLElement = fixture.nativeElement;
  return { fixture, http, refreshed, element };
}

afterEach(() => TestBed.resetTestingModule());

describe('Post-rest choices', () => {
  it('shows the configured icon on a named option without changing the selection', () => {
    const initial = view();
    initial.states[0].options[1].iconUrl = '/icons/winter.png';
    const {element, http} = setup(initial);
    expect(element.querySelector('img[src="/icons/winter.png"]')).not.toBeNull();
    expect(element.querySelectorAll<HTMLInputElement>('input[type=radio]')[1].checked).toBe(true);
    http.verify();
  });

  it('shows all configured effects and the character-level condition without restricting season selection', () => {
    const initial = view();
    Object.assign(initial.states[0].options[0], {description:'Téléporter un allié.', minimumCharacterLevel:3, descriptionUnlocked:false});
    Object.assign(initial.states[0].options[1], {description:'Effrayer une créature.', minimumCharacterLevel:3, descriptionUnlocked:false});
    const {fixture, element, http} = setup(initial);
    const previews = element.querySelectorAll('.state-option-description');
    expect(previews.length).toBe(2);
    expect(previews[0].textContent).toContain('Téléporter un allié.');
    expect(previews[1].textContent).toContain('Disponible au niveau 3');
    const radios = element.querySelectorAll<HTMLInputElement>('input[type=radio]');
    radios[0].click();
    fixture.detectChanges();
    expect(radios[0].checked).toBe(true);
    element.querySelector<HTMLButtonElement>('.confirm')!.click();
    const request = http.expectOne({method:'POST',url});
    expect(request.request.body.states).toEqual([{key:'season',optionKey:'spring'}]);
    request.flush({...initial,pending:false,token:null});
    http.verify();
  });

  it('preselects the previous season and both masteries, and confirms unchanged in one request', () => {
    const initial = view();
    const { fixture, http, refreshed, element } = setup(initial);
    const radios = element.querySelectorAll<HTMLInputElement>('input[type=radio]');
    const selects = element.querySelectorAll<HTMLSelectElement>('select');
    expect(radios[1].checked).toBe(true);
    expect([...selects].map(select => select.value)).toEqual(['11', '12']);
    const confirm = element.querySelector<HTMLButtonElement>('.confirm')!;
    expect(confirm.disabled).toBe(false);
    confirm.click();
    fixture.detectChanges();
    expect(confirm.disabled).toBe(true);
    const request = http.expectOne({ method: 'POST', url });
    expect(request.request.body).toEqual({ token: initial.token,
      states: [{ key: 'season', optionKey: 'winter' }], proficiencies: [{ ruleId: 7, proficiencyIds: [11, 12] }] });
    request.flush({ ...initial, pending: false, token: null });
    expect(refreshed).toHaveBeenCalledTimes(1);
    http.verify();
  });

  it('requires all choices for a first rest, and blocks duplicate proficiencies', () => {
    const { fixture, http, element } = setup(view(false));
    const confirm = element.querySelector<HTMLButtonElement>('.confirm')!;
    const selects = element.querySelectorAll<HTMLSelectElement>('select');
    expect(confirm.disabled).toBe(true);
    element.querySelector<HTMLInputElement>('input[type=radio]')!.click();
    selects[0].value = '11';
    selects[0].dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(selects[1].querySelector<HTMLOptionElement>('option[value="11"]')?.disabled).toBe(true);
    expect(confirm.disabled).toBe(true);
    selects[1].value = '13';
    selects[1].dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(confirm.disabled).toBe(false);
    confirm.click();
    const request = http.expectOne({ method: 'POST', url });
    expect(request.request.body.states).toEqual([{ key: 'season', optionKey: 'spring' }]);
    expect(request.request.body.proficiencies).toEqual([{ ruleId: 7, proficiencyIds: [11, 13] }]);
    request.flush({ ...view(false), pending: false, token: null });
    http.verify();
  });

  it('does not re-submit a stale token and reloads the choices on request', () => {
    const { fixture, http, refreshed, element } = setup(view());
    element.querySelector<HTMLButtonElement>('.confirm')!.click();
    http.expectOne({ method: 'POST', url }).flush({}, { status: 409, statusText: 'Conflict' });
    fixture.detectChanges();
    expect(element.textContent).toContain('Les choix ont changé');
    expect(element.querySelectorAll('select').length).toBe(0);
    element.querySelector<HTMLButtonElement>('.confirm')!.click();
    http.expectOne({ method: 'GET', url }).flush({ ...view(), pending: false, token: null });
    expect(refreshed).toHaveBeenCalledTimes(1);
    http.expectNone({ method: 'POST', url });
    http.verify();
  });

  it('requires a replacement if a previous mastery is now unavailable', () => {
    const invalid = view();
    invalid.proficiencies[0].options = invalid.proficiencies[0].options.filter(option => option.id !== 12);
    const { element, http } = setup(invalid);
    expect([...element.querySelectorAll<HTMLSelectElement>('select')].map(select => select.value)).toEqual(['11', '']);
    expect(element.querySelector<HTMLButtonElement>('.confirm')!.disabled).toBe(true);
    http.verify();
  });
});
