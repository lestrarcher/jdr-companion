import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PlayerPortal } from './player-portal';
import { installNativeDialogStub } from '../../../testing/native-dialog';
import { CharacterStateService } from '@core/services/character-state.service';
import { CampaignConfigurationRegistryService } from '@core/services/campaign-configuration-registry.service';
import { RestRequestApiService } from '@core/services/rest-request-api.service';
installNativeDialogStub();
function session(spells: unknown[]): any {
  return {id:1,revision:42,participating:true,campaign:{id:2,configurationKey:'strahd'},session:{id:3,name:'Session',status:'live'},
    levelUpAllowed:false,spells,activeEffects:[],updatedAt:'today',
    character:{slug:'test',name:'Test',type:'player',totalLevel:1,hitPoints:{maximumValue:10},classSummary:[],progressions:[],
      abilities:[],feats:[],actions:[],features:[],proficiencyBonus:2,resources:[],definition:{}},
    state:{hitPoints:{current:10,temporary:0},hitDice:[],progressions:[],resources:[]}};
}
afterEach(()=>{TestBed.inject(HttpTestingController).verify({ignoreCancelled:true}); TestBed.resetTestingModule(); vi.restoreAllMocks(); vi.unstubAllGlobals();});

describe('Temporary feature activation in the portal', () => {
  it('selects a recipient before spending and adopts a single targeted grant without a resource PATCH', async () => {
    vi.stubGlobal('matchMedia', vi.fn(() => ({matches:false,addEventListener:vi.fn(),removeEventListener:vi.fn()})));
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting(),provideRouter([]),
      {provide:ActivatedRoute,useValue:{snapshot:{paramMap:convertToParamMap({campaignId:'2',sessionId:'3',accessToken:'test'}),queryParamMap:convertToParamMap({tab:'status'})}}},
      {provide:CampaignConfigurationRegistryService,useValue:{getConfiguration:()=>({id:'2',name:'Test'})}},
      {provide:RestRequestApiService,useValue:{getLatest:()=>of(null)}}]});
    const f = TestBed.createComponent(PlayerPortal); const p = f.componentInstance as any;
    const http = TestBed.inject(HttpTestingController); const initial = session([]);
    initial.character.resources = [{slug:'bardic-inspiration-uses',name:'Inspiration bardique',maximum:3,rechargeType:'long-rest'}];
    initial.state.resources = [{id:'bardic-inspiration-uses',currentValue:3}];
    initial.character.features = [{id:1,slug:'bardic-inspiration',name:'Inspiration bardique',temporaryEffect:{key:'bardic-inspiration',target:'other-character',sourceCharacterId:1,manualChecks:['18 m et audition'],die:'d6'}}];
    http.expectOne('/api/public/characters/test').flush(initial); f.detectChanges(); await f.whenStable();
    p.activateTemporaryEffect('bardic-inspiration');
    expect(p.pendingEffectGrant()?.key).toBe('bardic-inspiration');
    http.expectNone(r => r.method === 'POST');
    p.activateTemporaryEffect('bardic-inspiration',2); p.activateTemporaryEffect('bardic-inspiration',2);
    const request = http.expectOne('/api/public/characters/test/temporary-effects/bardic-inspiration');
    expect(request.request.body).toEqual({revision:42,targetCharacterId:2,checksConfirmed:true});
    const granted = structuredClone(initial); granted.revision = 43; granted.state.resources[0].currentValue = 2;
    request.flush(granted); f.detectChanges(); await f.whenStable();
    expect(p.pendingEffectGrant()).toBeNull();
    expect(p.activeEffects()).toEqual([]);
    expect(TestBed.inject(CharacterStateService).character()?.resources[0].currentValue).toBe(2);
    http.expectNone(r => r.method === 'PATCH'); f.destroy();
  });
  it('adopts activation/removal responses immediately without a reload or a resource PATCH', async () => {
    vi.stubGlobal('matchMedia', vi.fn(() => ({matches:false,addEventListener:vi.fn(),removeEventListener:vi.fn()})));
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting(),provideRouter([]),
      {provide:ActivatedRoute,useValue:{snapshot:{paramMap:convertToParamMap({campaignId:'2',sessionId:'3',accessToken:'test'}),queryParamMap:convertToParamMap({tab:'status'})}}},
      {provide:CampaignConfigurationRegistryService,useValue:{getConfiguration:()=>({id:'2',name:'Test'})}},
      {provide:RestRequestApiService,useValue:{getLatest:()=>of(null)}}]});
    const fixture = TestBed.createComponent(PlayerPortal); const p = fixture.componentInstance as any;
    const http = TestBed.inject(HttpTestingController);
    const initial = session([]);
    initial.character.resources = [{slug:'bladesong',name:'Chant de lame',maximum:2,rechargeType:'long-rest'}];
    initial.state.resources = [{id:'bladesong',currentValue:2}];
    http.expectOne('/api/public/characters/test').flush(initial); fixture.detectChanges(); await fixture.whenStable();
    p.activateTemporaryEffect('bladesong'); p.activateTemporaryEffect('bladesong');
    const request = http.expectOne('/api/public/characters/test/temporary-effects/bladesong');
    expect(request.request.body).toEqual({revision:42});
    const activated = structuredClone(initial); activated.revision = 43;
    activated.state.resources[0].currentValue = 1;
    activated.character.armorClass = {value:17,complete:true};
    activated.character.movement = {walkingSpeed:12,movementSpeeds:{swim:6}};
    activated.character.conditionalModifiers = [{key:'concentration',type:'saving-throw-bonus',scope:'constitution:concentration',value:4,source:'Chant de lame'}];
    activated.activeEffects = [{id:12,type:'bladesong',name:'Chant de lame',amount:0,definitionVersion:1}];
    request.flush(activated); fixture.detectChanges(); await fixture.whenStable();
    expect(p.armorClass().value).toBe(17); expect(p.movement().walkingSpeed).toBe(12);
    expect(p.conditionalModifiers()).toHaveLength(1); expect(p.activeEffects()).toHaveLength(1);
    expect(TestBed.inject(CharacterStateService).character()?.resources[0].currentValue).toBe(1);
    http.expectNone(r => r.method === 'PATCH' || r.url === '/api/public/characters/test');
    p.removeActiveEffect(12);
    const removal = http.expectOne('/api/public/characters/test/active-effects/12'); expect(removal.request.method).toBe('DELETE');
    const removed = structuredClone(activated); removed.revision = 44; removed.activeEffects = [];
    removed.character.conditionalModifiers = []; removed.character.armorClass.value = 13; removed.character.movement.walkingSpeed = 9;
    removal.flush(removed); fixture.detectChanges(); await fixture.whenStable();
    expect(p.armorClass().value).toBe(13); expect(p.conditionalModifiers()).toEqual([]); expect(p.activeEffects()).toEqual([]);
    expect(TestBed.inject(CharacterStateService).character()?.resources[0].currentValue).toBe(1);
    http.expectNone(r => r.method === 'PATCH' || r.url === '/api/public/characters/test');
    // Inventory equipmentChanged already refreshes the full profile through this handler.
    const armor = {key:'armor-stealth',type:'skill-disadvantage',scope:'stealth',identity:'equipment:12',source:'Cotte de mailles'};
    for (const modifiers of [[armor], []]) {
      p.refreshSpells();
      const refreshed = structuredClone(removed); refreshed.character.conditionalModifiers = modifiers;
      http.expectOne('/api/public/characters/test').flush(refreshed); fixture.detectChanges(); await fixture.whenStable();
      expect(p.conditionalModifiers()).toEqual(modifiers);
      expect(p.activeEffects()).toEqual([]);
    }
    fixture.destroy();
  });
});
