import { TestBed, ComponentFixture } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { SessionCharacters } from './session-characters';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';

installNativeDialogStub();

describe('MJ lightweight session projection', () => {
  let fixture: ComponentFixture<SessionCharacters>;
  let component: any;
  let http: HttpTestingController;
  const url = '/api/sessions/2/characters/dashboard';
  const state = (id: number, participating = true) => ({
    id, revision: 4, character: { id, name: `Hero ${id}`, hitPoints: { maximumValue: 20 },
      resources: [{ slug: 'pool', maximum: 2 }],
      progressions: [{ definitionId: 1, slug: 'story', name: 'Story', stages: [] }] },
    participating, levelUpAllowed: false, accessToken: 'local-fixture',
    activeEffects: [{ id: 5, type: 'aid', amount: 4, sourceCharacter: { id, name: `Hero ${id}` } }],
    state: { hitPoints: { current: 8, temporary: 2, effectiveMaximum: 24 }, inspiration: false,
      resources: [{ id: 'pool', currentValue: 1 }], progressions: [{ id: 'story', currentValue: 2 }] },
  });
  beforeEach(() => {
    TestBed.configureTestingModule({ imports: [SessionCharacters], providers: [provideHttpClient(), provideHttpClientTesting()] });
    http = TestBed.inject(HttpTestingController);
    fixture = TestBed.createComponent(SessionCharacters);
    component = fixture.componentInstance;
    fixture.componentRef.setInput('campaignId', 1);
    fixture.componentRef.setInput('sessionId', 2);
    fixture.componentRef.setInput('restRequests', []);
    fixture.detectChanges();
    http.expectOne('/api/campaigns/1/characters').flush({ characters: [1, 2, 3].map(id => ({
      id, name: `Hero ${id}`, playerName: null, classLevels: [],
    })) });
    http.expectOne(url).flush({ states: [state(1), state(2, false)] });
    fixture.detectChanges();
  });
  afterEach(() => { fixture.destroy(); http.verify(); });

  it('renders active, inactive and never-enrolled characters without a spell directory', () => {
    expect(component.activeCharacters().length).toBe(1);
    expect(component.availableCharacters().length).toBe(2);
    expect(fixture.nativeElement.textContent).toContain('Hero 1');
    expect(fixture.nativeElement.textContent).toContain('Hero 2');
    expect(fixture.nativeElement.textContent).toContain('Hero 3');
    expect(fixture.nativeElement.textContent).toContain('24');
    expect(component.sessionStates()[0].spells).toBeUndefined();
  });

  const releasedSummary = {id:10,groupId:5,groupName:'Convocation',name:'Démon libéré',
    control:'independent',presence:'present',hitPoints:{current:61,maximum:68,temporary:0},imageUrl:null};
  const companionSummary = {id:11,groupId:6,groupName:'Familiers',name:'Hibou',
    control:'player',presence:'absent',hitPoints:{current:1,maximum:1,temporary:0},imageUrl:null};

  it('lists all creatures below the character cards, opens the selected profile on demand and updates the list on ending', () => {
    expect(fixture.nativeElement.querySelector('.session-creatures')).toBeNull();
    http.expectNone(request=>request.url.includes('/controlled-creatures'));
    component.refreshCharacters(true);
    const dashboard = {states:[{...state(1),controlledCreatureCount:1,controlledCreatures:[releasedSummary]},
      {...state(2),controlledCreatureCount:1,controlledCreatures:[companionSummary]}]};
    http.expectOne(url).flush(dashboard); fixture.detectChanges();
    const section = fixture.nativeElement.querySelector('.session-creatures') as HTMLElement;
    expect(section).not.toBeNull();
    expect(section.querySelectorAll('.session-creature-card').length).toBe(2);
    expect(section.textContent).toContain('Hero 1');
    expect(section.textContent).toContain('Hero 2');
    expect(section.textContent).toContain('Hibou');
    expect(section.textContent).toContain('Absente');
    expect(fixture.nativeElement.querySelector('app-active-character-card .creatures-action')).toBeNull();
    const button = section.querySelector('.session-creature-card--independent') as HTMLButtonElement;
    expect(button.textContent).toContain('Démon libéré');
    expect(button.textContent).toContain('Indépendante');
    expect(button.textContent).toContain('61 / 68 PV');
    http.expectNone(request=>request.url.includes('/controlled-creatures'));
    button.click(); fixture.detectChanges();
    const modal = fixture.nativeElement.querySelector('app-character-creatures-modal dialog') as HTMLDialogElement;
    expect(modal.open).toBe(true);
    const creaturesUrl = '/api/characters/1/controlled-creatures';
    const group = {
      id:5, name:'Convocation', kind:'summon', revision:1, source:{type:'spell',label:'Convocation',key:null,castId:'cast',castingLevel:5},
      concentrationId:'cast', concentrationActive:false, durationMinutes:60, createdAt:'2026-12-19T13:00:00Z', endedAt:null,
      profiles:[{id:7,slug:'demon',name:'Démon',creatureType:'fiend',creatureSubtypes:['demon'],challengeRating:'5',imageUrl:null,
        statBlock:{armorClass:15,hitPoints:68,abilities:{str:18,dex:15,con:16,int:7,wis:14,cha:9},speed:{walk:12}},
        naturalWeapons:[],features:[]}],
      creatures:[{id:10,referenceId:7,name:'Démon libéré',appearance:null,personality:null,presence:'present',control:'independent',
        hitPoints:{current:60,maximum:68,temporary:0},canEdit:true,canEnd:true,canSetPresence:true,canSetControl:true}],canEnd:true,
    };
    http.expectOne(creaturesUrl).flush({groups:[group]}); fixture.detectChanges();
    expect(modal.textContent).toContain('Démon libéré');
    expect(modal.textContent).not.toContain('Attribuer des créatures');
    expect(modal.querySelector('.profile-sheet')?.textContent).toContain('Démon');
    expect(modal.textContent).toContain('Changer le contrôle');
    expect(section.textContent).toContain('60 / 68 PV');
    http.expectNone(creaturesUrl+'/references');
    (modal.querySelector('.group-heading button') as HTMLButtonElement).click(); fixture.detectChanges();
    (modal.querySelector('.confirmation .danger') as HTMLButtonElement).click(); fixture.detectChanges();
    expect((modal.querySelector('.close-button') as HTMLButtonElement).disabled).toBe(true);
    const request = http.expectOne(creaturesUrl+'/5/end');
    expect(request.request.body).toEqual({revision:1});
    component.refreshCharacters(true);
    const staleDashboard = http.expectOne(url);
    request.flush({group:{...group,endedAt:'2026-12-19T13:05:00Z',revision:2}}); fixture.detectChanges();
    staleDashboard.flush(dashboard); fixture.detectChanges();
    expect(modal.textContent).toContain('Aucun compagnon ni invocation active');
    expect(section.querySelectorAll('.session-creature-card').length).toBe(1);
    expect(section.textContent).not.toContain('Démon libéré');
    expect(section.textContent).toContain('Hibou');
    (modal.querySelector('.close-button') as HTMLButtonElement).click();
    modal.dispatchEvent(new Event('close')); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-character-creatures-modal')).toBeNull();
    http.expectNone(request=>request.url.includes('/controlled-creatures'));
  });

  it('keeps independent creatures through full mutation responses even when the player tab is unavailable', () => {
    component.refreshCharacters(true);
    http.expectOne(url).flush({states:[{...state(1),controlledCreatureCount:1,controlledCreatures:[releasedSummary]},state(2,false)]});
    component.toggleLevelUpPermission(component.activeCharacters()[0]);
    http.expectOne('/api/sessions/2/characters/1/level-up-permission').flush({...state(1),revision:5,hasControlledCreatures:false,spells:[]});
    expect(component.sessionStates()[0].controlledCreatureCount).toBe(1);
    expect(component.sessionStates()[0].controlledCreatures).toEqual([releasedSummary]);
  });

  it('ends a caster concentration and refreshes the other beneficiaries', () => {
    component.refreshCharacters(true);
    http.expectOne(url).flush({states:[{...state(1), concentration:{id:'cast-1', spellId:12, name:'Bénédiction'}}, state(2, false)]});
    fixture.detectChanges();
    const card = fixture.nativeElement.querySelector('app-character-concentration');
    expect(card.textContent).toContain('Bénédiction');
    card.querySelector('button').click();
    const request = http.expectOne('/api/sessions/2/characters/1/concentration/cast-1');
    expect(request.request.method).toBe('DELETE');
    request.flush({...state(1), concentration:null, revision:5});
    http.expectOne(url).flush({states:[{...state(1), concentration:null, activeEffects:[], revision:5}, {...state(2, false), activeEffects:[]}]});
    fixture.detectChanges();
    expect(card.querySelector('section')).toBeNull();
    expect(component.sessionStates()[1].activeEffects).toEqual([]);
  });

  it('opens shared effect details from the compact MJ tile and confirms termination', () => {
    const effects = fixture.nativeElement.querySelector('app-active-character-card app-character-active-effects');
    expect(effects.querySelector('.effects').textContent).not.toContain('Aide');
    expect(effects.querySelector('.effect-card').getAttribute('title')).toBe('Aide');
    expect(effects.querySelector('.effects').textContent).not.toContain('PV maximum');
    effects.querySelector('.effect-card').click(); fixture.detectChanges();
    expect(effects.querySelector('dialog').open).toBe(true);
    expect(effects.querySelector('dialog').textContent).toContain('Maximum de PV : +4');
    expect(effects.querySelector('.effects small')).toBeNull();
    expect(effects.querySelector('.effect-end')).toBeNull();
    effects.querySelector('dialog .actions button').click(); fixture.detectChanges();
    http.expectNone('/api/sessions/2/characters/1/active-effects/5');
    const buttons = Array.from(effects.querySelectorAll('dialog button')) as HTMLButtonElement[];
    buttons.find(button => button.textContent === 'Confirmer')!.click();
    const request = http.expectOne('/api/sessions/2/characters/1/active-effects/5');
    expect(request.request.method).toBe('DELETE');
    request.flush({...state(1), activeEffects: [], revision: 5}); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-active-character-card app-character-active-effects')).toBeNull();
  });

  it('coalesces refreshes and adopts derived HP/resources/effects even at equal revision', () => {
    component.refreshCharacters(true);
    component.refreshCharacters(true);
    const updated = state(1);
    updated.state.hitPoints.effectiveMaximum = 30;
    updated.state.resources[0].currentValue = 0;
    updated.activeEffects = [];
    http.expectOne(url).flush({ states: [updated, state(2, false)] });
    expect(component.sessionStates()[0]).toEqual(updated);
    expect(component.refreshingCharacters()).toBe(false);
  });

  it('keeps participation and level-up mutation responses compatible with the projection', () => {
    component.addToSession(component.availableCharacters()[0]);
    http.expectOne('/api/sessions/2/characters/2').flush({ ...state(2), revision: 5, spells: [] });
    expect(component.activeCharacters().length).toBe(2);
    component.toggleLevelUpPermission(component.activeCharacters()[0]);
    const permission = http.expectOne('/api/sessions/2/characters/1/level-up-permission');
    permission.flush({ ...state(1), revision: 5, levelUpAllowed: true, spells: [] });
    expect(component.sessionStates()[0].levelUpAllowed).toBe(true);
    component.removeFromSession(component.activeCharacters()[0]);
    http.expectOne('/api/sessions/2/characters/1').flush({ ...state(1, false), revision: 6, spells: [] });
    expect(component.availableCharacters().length).toBe(2);
  });

  it('opens statistics with its existing on-demand inventory read', () => {
    component.openStatistics(component.activeCharacters()[0]);
    http.expectOne(url).flush({ states: [state(1), state(2, false)] });
    http.expectOne('/api/characters/1/magic-items').flush({
      attunedCount: 0, attunementLimit: 3, effectiveAbilities: [], ownedItems: [],
    });
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-character-statistics-modal')).not.toBeNull();
    component.closeStatistics();
    expect(component.statisticsCharacter()).toBeNull();
  });

  it('adopts the full HP mutation response immediately after a lightweight read', () => {
    component.adjustMaximumHitPoints({ character: component.activeCharacters()[0], amount: 3, direction: -1 });
    const request = http.expectOne('/api/sessions/2/characters/1/hit-points/maximum-adjustment');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual({ delta: -3 });
    const updated = state(1);
    updated.state.hitPoints.effectiveMaximum = 21;
    request.flush({ ...updated, revision: 5, spells: [] });
    expect(component.sessionStates()[0].state.hitPoints.effectiveMaximum).toBe(21);
    expect(component.changingMaximumHitPointsId()).toBeNull();
  });

  it('opens progression details with the independent reference request', () => {
    component.openProgression(component.activeCharacters()[0]);
    http.expectOne(url).flush({ states: [state(1), state(2, false)] });
    http.expectOne(request => request.url.includes('/progressions')).flush({ progressions: [] });
    fixture.detectChanges();
    expect(component.progressionDetails()[0].current).toBe(2);
    expect(fixture.nativeElement.querySelector('app-character-progression-modal')).not.toBeNull();
  });

  it('keeps rest decisions independent and updates after ending an effect', () => {
    let decision: unknown;
    component.restRequestResolved.subscribe((value: unknown) => decision = value);
    component.resolveRestRequest(9, true);
    expect(decision).toEqual({ requestId: 9, approved: true });
    component.terminateActiveEffect({ character: component.activeCharacters()[0], effectId: 5 });
    http.expectOne(request => request.method === 'DELETE' && request.url.includes('/active-effects/5'))
      .flush({ ...state(1), revision: 5, activeEffects: [], spells: [] });
    expect(component.sessionStates()[0].activeEffects).toEqual([]);
  });
});
