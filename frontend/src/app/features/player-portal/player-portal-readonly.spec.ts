import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting, HttpTestingController } from '@angular/common/http/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PlayerPortal } from './player-portal';
import { CharacterStateService } from '@core/services/character-state.service';
import { CampaignConfigurationRegistryService } from '@core/services/campaign-configuration-registry.service';
import { RestRequestApiService } from '@core/services/rest-request-api.service';
import { CharacterVitals } from './components/character-vitals/character-vitals';
import { CharacterResources } from './components/character-resources/character-resources';
import { CharacterMagicItems } from './components/character-magic-items/character-magic-items';
import { CharacterProgressions } from './components/character-progressions/character-progressions';
import { CharacterStoredValues } from './components/character-stored-values/character-stored-values';
import { CharacterInfusions } from './components/character-infusions/character-infusions';

function snapshot(status: string, artificer: boolean): any {
  return { revision: 4, campaign:{id:2,configurationKey:'strahd'}, session:{id:3,status}, levelUpAllowed:false,
    character:{slug:'test',name:artificer?'Bloup':'Nikita',type:'player',totalLevel:1,
      hitPoints:{maximumValue:10},classSummary:[],progressions:[],abilities:[],feats:[],actions:[],
      training:{proficiencies:[],languages:[],expertises:[]}, proficiencyBonus:2,
      features:artificer?[{slug:'magical-tinkering',name:'Bricolages magiques',visible:true}]:[],
      resources:[{slug:'spell-slot-1',name:'Emplacements niveau 1',maximum:3,rechargeType:'long-rest'},
        ...(artificer?[{slug:'magical-tinkering',name:'Bricolages magiques',maximum:3,rechargeType:'none'}]:[])],
      definition:{resources:[{id:'magical-tinkering',resetPeriod:'manual',allowManualIncrease:true}]},
    },
    state:{hitPoints:{current:8,temporary:1},hitDice:[],resources:[{id:'magical-tinkering',currentValue:2}],progressions:[],
      magicalTinkeringNotes:'Lampe rouge',inspiration:true},
  };
}

async function setup(status: string, artificer: boolean, desktop = false, infusionClasses: string[] = [], withProgression = false) {
  vi.stubGlobal('matchMedia', vi.fn(() => ({matches:desktop,addEventListener:vi.fn(),removeEventListener:vi.fn()})));
  TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting(),provideRouter([]),
    {provide:ActivatedRoute,useValue:{snapshot:{paramMap:convertToParamMap({campaignId:'2',sessionId:'3',accessToken:'test'})}}},
    {provide:CampaignConfigurationRegistryService,useValue:{getConfiguration:()=>({id:'2',name:'Test campaign'})}},
    {provide:RestRequestApiService,useValue:{getLatest:()=>of(null)}},
  ]});
  const fixture=TestBed.createComponent(PlayerPortal);
  const http=TestBed.inject(HttpTestingController);
  const response = snapshot(status,artificer);
  if (withProgression) {
    response.character.progressions = [{id: 1, definitionId: 1, slug: 'story', name: 'Story', description: null, minimumValue: 0, maximumValue: 5, accentColor: null, gainLabel: null, spendLabel: null, bulkAdjustmentEnabled: false, stages: []}];
    response.state.progressions = [{id: 'story', currentValue: 2}];
  }
  if (infusionClasses.length) {
    response.character.features.push({slug:'infusions-known',name:'Imprégnations connues',visible:true,sourceType:'class',sourceName:'Artificier'});
    response.character.classLevels = infusionClasses.map((slug, index) => ({position:index+1,characterClass:{slug,name:slug}}));
    response.character.totalLevel = infusionClasses.length;
  }
  http.expectOne('/api/public/characters/test').flush(response);
  await fixture.whenStable();
  return {fixture,http,component:fixture.componentInstance as any};
}

function flushWildShapeRequests(http: HttpTestingController): void {
  for (const request of http.match(r => r.method === 'GET' && r.url === '/api/public/characters/test/wild-shape')) {
    if (!request.cancelled) request.flush({wildShape:{usesRemaining:0,active:null}});
  }
}

afterEach(()=> { TestBed.resetTestingModule(); vi.unstubAllGlobals(); });

describe('One player sheet, read-only outside LIVE',()=> {
  it.each([false,true])('shows the creatures tab only for active groups (desktop=%s)', async (desktop) => {
    const {fixture,http,component} = await setup('live',false,desktop);
    const button = () => fixture.nativeElement.querySelector('button[aria-label="Créatures"]');
    for (const request of http.match('/api/public/characters/test')) request.flush({...snapshot('live',false),hasControlledCreatures:false});
    fixture.detectChanges();
    expect(button()).toBeNull();
    http.expectNone('/api/public/characters/test/controlled-creatures');

    // Same revision is legitimate for a creature granted by the MJ.
    component.refreshCharacterIfChanged();
    http.expectOne('/api/public/characters/test').flush({...snapshot('live',false),hasControlledCreatures:true});
    fixture.detectChanges();
    expect(button()).not.toBeNull();
    http.expectNone('/api/public/characters/test/controlled-creatures');

    button().click();fixture.detectChanges();
    expect(component.activeTab()).toBe('controlled-creatures');
    const list = http.expectOne('/api/public/characters/test/controlled-creatures');
    // A group removed elsewhere before opening its panel is not a permanent empty tab.
    list.flush({groups:[]});fixture.detectChanges();
    expect(component.activeTab()).toBe('status');expect(button()).toBeNull();
    for (const request of http.match('/api/public/characters/test')) request.flush({...snapshot('live',false),hasControlledCreatures:false});
    flushWildShapeRequests(http);
    fixture.destroy();http.verify({ignoreCancelled:true});
  });

  it('opens the global post-rest dialog on a profile refresh and displays the confirmed season', async () => {
    const {fixture,http,component} = await setup('live', false);
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot('live', false));
    component.selectTab('statistics');
    component.refreshCharacterIfChanged();
    const pending = { ...snapshot('live', false), postRestChoicesPending: true, postRestStates: [] };
    http.expectOne('/api/public/characters/test').flush(pending);
    fixture.detectChanges();
    const choice = { key: 'season', label: 'Saison', featureKey: 'fey-step', selected: 'winter',
      options: [{ key: 'winter', label: 'Hiver' }] };
    const view = { pending: true, token: 'a'.repeat(64), states: [choice], proficiencies: [] };
    http.expectOne({ method: 'GET', url: '/api/public/characters/test/post-rest-choices' }).flush(view);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-post-rest-choices-modal')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.dashboard-content').hasAttribute('inert')).toBe(true);
    fixture.nativeElement.querySelector('app-post-rest-choices-modal .confirm').click();
    http.expectOne({ method: 'POST', url: '/api/public/characters/test/post-rest-choices' }).flush({ ...view, pending: false, token: null });
    const confirmed = { ...pending, postRestChoicesPending: false,
      postRestStates: [{ key: 'season', featureKey: 'fey-step', label: 'Saison', optionKey: 'winter', optionLabel: 'Hiver' }] };
    http.expectOne('/api/public/characters/test').flush(confirmed);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-post-rest-choices-modal')).toBeNull();
    expect(fixture.nativeElement.querySelector('.post-rest-active-states').textContent).toContain('Hiver');
    expect(fixture.nativeElement.querySelector('.dashboard-content').hasAttribute('inert')).toBe(false);
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it('refreshes HP and abilities after history changes even with the same state revision', async () => {
    const {fixture,http,component} = await setup('live', false);
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot('live', false));
    component.refreshCharacterIfChanged();
    const response = snapshot('live', false);
    response.character.hitPoints = {maximumValue: 23, baseValue: 12, constitutionModifier: 4, constitutionBonus: 8,
      featureBonus: 3, featureContributions: [], complete: true, missingLevelPositions: []};
    response.character.abilities = [{ability:'constitution',effectiveValue:18,modifier:4}];
    response.state.hitPoints.effectiveMaximum = 11;
    response.state.hitPoints.maximumAdjustment = -1;
    http.expectOne('/api/public/characters/test').flush(response);
    await fixture.whenStable();
    expect(component.characterState().hitPoints.maximum).toBe(11);
    expect(component.characterState().hitPoints.current).toBe(8);
    expect(component.abilities()[0].effectiveValue).toBe(18);
    expect(component.hitPointCalculation().maximumValue).toBe(23);
    expect(component.hitPointAdjustment()).toBe(-1);
    http.expectNone(r => r.method !== 'GET');
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it('refreshes the full profile after equipment changes', async () => {
    const {fixture,http,component} = await setup('live', false);
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot('live', false));
    component.refreshSpells(); // Existing equipmentChanged output.
    const response = snapshot('live', false);
    response.character.hitPoints.maximumValue = 19;
    response.character.abilities = [{ability:'constitution',effectiveValue:18,modifier:4}];
    http.expectOne('/api/public/characters/test').flush(response);
    await fixture.whenStable();
    expect(component.characterState().hitPoints.maximum).toBe(19);
    expect(component.abilities()[0].modifier).toBe(4);
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it('refreshes item saving throw bonuses after equipping, attuning or removing an item', async () => {
    const {fixture,http,component} = await setup('live', false);
    vi.spyOn(component, 'refreshCharacterIfChanged').mockImplementation(() => {});
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot('live', false));
    const cape = ['strength','dexterity','constitution','intelligence','wisdom','charisma'].map(scope => ({
      key:'protection-'+scope,type:'saving-throw-bonus',scope,value:1,identity:'item:42',source:'Cape de protection',
    }));
    for (const modifiers of [[],cape,[],cape]) {
      component.refreshSpells();
      const response = snapshot('live', false);
      response.character.conditionalModifiers = modifiers;
      http.expectOne('/api/public/characters/test').flush(response);
      await fixture.whenStable();
      expect(component.conditionalModifiers()).toEqual(modifiers);
    }
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it('adopts recalculated HP and Constitution from the progression save response', async () => {
    const {fixture,http,component} = await setup('live', false);
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot('live', false));
    component.refreshSpells();
    const response = snapshot('live', false);
    response.character.progressions = [{slug:'story',name:'Story',minimumValue:0,maximumValue:5,stages:[]}];
    response.state.progressions = [{id:'story',currentValue:2}];
    http.expectOne('/api/public/characters/test').flush(response);
    await fixture.whenStable();
    component.handleProgressionChange({progressionId:'story',change:1});
    await fixture.whenStable();
    await vi.waitFor(() => {
      const request = http.expectOne(r => r.method === 'PATCH' && r.url === '/api/public/characters/test');
      response.revision = 5;
      response.state.progressions = [{id:'story',currentValue:3}];
      response.character.hitPoints.maximumValue = 23;
      response.character.abilities = [{ability:'constitution',effectiveValue:18,modifier:4}];
      request.flush(response);
    });
    await fixture.whenStable();
    expect(component.characterState().hitPoints.maximum).toBe(23);
    expect(component.characterState().hitPoints.current).toBe(8);
    expect(component.abilities()[0].effectiveValue).toBe(18);
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });
  it.each([false, true])('offers infusion preparation after approved long rest only when eligible (%s)', async eligible => {
    const {fixture,http,component} = await setup('live', true, false, eligible ? ['fighter','artificer','artificer'] : []);
    const url = '/api/public/characters/test/infusions';
    if (eligible) {
      http.expectOne(url).flush({known:[],active:[],quota:2,preparation:{id:null,open:false}});
      http.expectOne(`${url}/recipients`).flush({recipients:[]});
    }
    component.activeTab.set('statistics'); await fixture.whenStable();
    component.handleRestRequestUpdate({id:99,status:'approved',type:'long-rest'});
    const response = snapshot('live',true);
    if (eligible) response.character.features.push({slug:'infusions-known',name:'Imprégnations connues',visible:true,sourceType:'class',sourceName:'Artificier'});
    for (const request of http.match('/api/public/characters/test')) request.flush(response);
    await fixture.whenStable();
    if (eligible) {
      expect(component.activeTab()).toBe('status');
      http.expectOne(url).flush({known:[],active:[],quota:2,preparation:{id:'rest-phase',open:true}});
      http.expectOne(`${url}/recipients`).flush({recipients:[]});
      await fixture.whenStable();
      expect(fixture.nativeElement.textContent).toContain('Après le repos long');
    } else {
      expect(component.activeTab()).toBe('statistics'); http.expectNone(url);
    }
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });
  it.each([['artificer','artificer'], ['fighter','artificer','artificer']])('shows infusion management in State with acquired capability (%j)', async (...classes) => {
    const {fixture,http,component} = await setup('live', true, false, classes);
    const url = '/api/public/characters/test/infusions';
    http.expectOne(url).flush({known:[],active:[],quota:2});
    http.expectOne(`${url}/recipients`).flush({recipients:[]});
    await fixture.whenStable();
    const panel = fixture.nativeElement.querySelector('[aria-labelledby="infusions-section-title"]');
    expect(panel.classList.contains('magic-section')).toBe(true);
    expect(panel.parentElement.classList.contains('spell-resource-column')).toBe(true);
    expect(panel.querySelector('.counter').textContent).toContain('0 / 2');
    // The existing profile refresh is still connected to successful mutations.
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot('live',true));
    // Keep the capability while testing the output independently of the initial refresh.
    component.features.set([{slug:'infusions-known',name:'Imprégnations connues',visible:true,sourceType:'class',sourceName:'Artificier'}]);
    fixture.debugElement.query(By.directive(CharacterInfusions)).componentInstance.changed.emit();
    const refresh = snapshot('live',true);
    refresh.character.features.push({slug:'infusions-known',name:'Imprégnations connues',visible:true,sourceType:'class',sourceName:'Artificier'});
    http.expectOne('/api/public/characters/test').flush(refresh);
    await fixture.whenStable();
    component.selectTab('features'); await fixture.whenStable();
    http.expectOne('/api/public/characters/test/spells/ability-choices').flush({choices:[]});
    expect(fixture.nativeElement.querySelector('app-character-infusions')).toBeNull();
    expect(fixture.nativeElement.textContent).toContain('Imprégnations connues');
    http.expectNone(url);
    for (const request of http.match('/api/public/characters/test/spells')) request.flush({spells:[],preparations:[]});
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it.each([true, false])('refreshes armor class and its source immediately after equipped=%s', async equipped => {
    const {fixture, http, component} = await setup('live', false);
    component.selectTab('possessions'); await fixture.whenStable();
    http.expectOne('/api/public/characters/test/wallet').flush({wallet:{goldPieces:0}});
    const owned = {id: 71, quantity: 1, equipped: !equipped, attuned: false, magicItem: {id: 8, name: 'Cuir', category: 'armor', equippable: true, abilityEffects: [], requiresAttunement: false}};
    http.expectOne('/api/public/characters/test/magic-items').flush({ownedItems:[owned],attunedCount:0,attunementLimit:3});
    await fixture.whenStable();
    const items = fixture.debugElement.query(By.directive(CharacterMagicItems)).componentInstance as any;
    // Complete the initial background refresh before asserting the mutation-triggered GET.
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot('live', false));
    items.toggleEquipped(owned);
    const mutation = http.expectOne('/api/public/characters/test/magic-items/71');
    expect(mutation.request.body).toEqual({equipped});
    mutation.flush({ownedItems:[{...owned,equipped}],attunedCount:0,attunementLimit:3});
    const response = snapshot('live', false) as any;
    response.character.armorClass = {value:14, complete:true, source:'Cuir', formula:'11 + DEX retenue (3)', reasons:[], warnings:['Bonus magiques non calculés.']};
    if (!equipped) response.character.armorClass = {value:13, complete:true, source:'Sans armure', formula:'10 + DEX retenue (3)', reasons:[], warnings:[]};
    response.character.armorClass.contributions = [
      {kind:'base', source:response.character.armorClass.source, label:'Base', value:equipped ? 11 : 10},
      {kind:'ability', source:response.character.armorClass.source, label:'DEX retenue', value:3},
    ];
    http.expectOne('/api/public/characters/test').flush(response);
    await fixture.whenStable();
    component.selectTab('statistics'); await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('.statistics-armor-detail').textContent).toContain(equipped ? 'Cuir' : 'Base');
    expect(fixture.nativeElement.querySelector('.statistics-armor-part b').textContent).toBe(equipped ? '11' : '10');
    expect(fixture.nativeElement.querySelector('.statistics-armor summary strong').textContent).toBe(String(response.character.armorClass.value));
    expect(component.armorClass().value).toBe(response.character.armorClass.value);
    if (equipped) expect(fixture.nativeElement.textContent).not.toContain('Bonus magiques non calculés.');
    for (const request of http.match('/api/public/characters/test/spells')) request.flush({ spells: [], preparations: [] });
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it.each([['live',true],['closed',true],['live',false],['closed',false]])('renders the same sections: %s artificer=%s',async(status,artificer)=> {
    const {fixture,http,component}=await setup(status as string,artificer as boolean, false, [], true);
    const closed=status==='closed';
    expect(fixture.nativeElement.querySelector('.character-dashboard')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('.portal-message')).toBeNull();
    expect(fixture.nativeElement.querySelector('app-character-infusions')).toBeNull();
    expect(fixture.nativeElement.textContent).toContain('Emplacements & sorts');
    expect(fixture.nativeElement.textContent).toContain('I');
    const vitals=fixture.debugElement.query(By.directive(CharacterVitals)).componentInstance as any;
    const resources=fixture.debugElement.query(By.directive(CharacterResources)).componentInstance as any;
    expect(vitals.readonly()).toBe(closed); expect(resources.readonly()).toBe(closed);
    if(artificer) {
      expect(fixture.nativeElement.textContent).toContain('Bricolages magiques');
      if(closed) { expect(fixture.nativeElement.textContent).toContain('Lampe rouge'); expect(fixture.nativeElement.querySelector('textarea')).toBeNull(); }
    }
    if(closed) {
      const state=TestBed.inject(CharacterStateService); const before=structuredClone(state.character());
      vitals.hitPointAmount=2; vitals.applyDamage(); vitals.heal(); vitals.changeTemporaryHitPoints(1);
      resources.changeResource(state.character()!.resources[0],-1);
      expect(state.character()).toEqual(before);
    }
    component.selectTab('status'); await fixture.whenStable();
    expect(fixture.debugElement.query(By.directive(CharacterProgressions)).componentInstance.readonly()).toBe(closed);
    expect(fixture.debugElement.query(By.directive(CharacterStoredValues)).componentInstance.readonly()).toBe(closed);
    for(const tab of ['statistics','features','spells']) {
      component.selectTab(tab); await fixture.whenStable();
      expect(component.activeTab()).toBe(tab);
      expect(fixture.nativeElement.querySelector('.character-dashboard')).not.toBeNull();
    }
    expect(fixture.nativeElement.textContent).toContain('Sorts et incantations');
    component.selectTab('possessions'); await fixture.whenStable();
    http.expectOne('/api/public/characters/test/wallet').flush({wallet:{goldPieces:12}});
    http.expectOne('/api/public/characters/test/magic-items').flush({ownedItems:[],attunedCount:0,attunementLimit:3});
    await fixture.whenStable();
    expect(fixture.nativeElement.textContent).toContain('Bourse');
    if(closed) {
      expect(fixture.nativeElement.querySelector('.wallet-operation')).toBeNull();
      const items=fixture.debugElement.query(By.directive(CharacterMagicItems)).componentInstance as any;
      items.toggleEquipped({}); items.toggleAttuned({}); items.spendCharge({}); items.restoreCharge({});
    }
    http.expectNone(r=>r.method!=='GET');
    for (const request of http.match('/api/public/characters/test')) request.flush(snapshot(status as string, artificer as boolean));
    // The spells tab loads its own directory; complete that GET before verifying the test backend.
    for (const request of http.match('/api/public/characters/test/spells')) request.flush({ spells: [], preparations: [] });
    for (const request of http.match('/api/public/characters/test/spells/ability-choices')) if (!request.cancelled) request.flush({ choices: [] });
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it('updates the same sheet from LIVE to CLOSED and back without writing on status changes', async () => {
    const {fixture,http,component}=await setup('live',true);
    for (const status of ['closed','live']) {
      const pending=http.match('/api/public/characters/test');
      if (pending.length) pending.forEach(request=>request.flush(snapshot(status,true)));
      else {
        component.refreshCharacterIfChanged();
        http.expectOne('/api/public/characters/test').flush(snapshot(status,true));
      }
      await fixture.whenStable();
      expect(component.canEdit()).toBe(status==='live');
      expect(fixture.nativeElement.querySelector('.character-dashboard')).not.toBeNull();
      expect(fixture.debugElement.query(By.directive(CharacterVitals)).componentInstance.readonly()).toBe(status==='closed');
      http.expectNone(request=>request.method!=='GET');
    }
    flushWildShapeRequests(http);
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });

  it('keeps desktop navigation usable despite pending preparation/rest in CLOSED',async()=> {
    const {fixture,http,component}=await setup('closed',true,true);
    component.characterActions.set({prepared:[],preparationPending:true});
    component.actions.set([{slug:'aid',requiresPreparation:true}]);
    await fixture.whenStable();
    expect(fixture.nativeElement.querySelector('.dashboard-content').hasAttribute('inert')).toBe(false);
    expect(fixture.nativeElement.querySelector('app-action-preparation-modal')).toBeNull();
    component.selectTab('features'); await fixture.whenStable(); expect(component.activeTab()).toBe('features');
    http.expectNone(r=>r.method!=='GET'); fixture.destroy();
  });
});
