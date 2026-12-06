import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PlayerPortal } from './player-portal';
import { CampaignConfigurationRegistryService } from '@core/services/campaign-configuration-registry.service';
import { RestRequestApiService } from '@core/services/rest-request-api.service';
import { installNativeDialogStub } from '../../../testing/native-dialog';

installNativeDialogStub();
afterEach(() => { TestBed.resetTestingModule(); vi.unstubAllGlobals(); });
describe('Player concentration', () => {
  it('loads persistent concentration and ends it without reloading or writing a global state', async () => {
    vi.stubGlobal('matchMedia', vi.fn(() => ({matches:false, addEventListener:vi.fn(), removeEventListener:vi.fn()})));
    TestBed.configureTestingModule({providers:[provideHttpClient(), provideHttpClientTesting(), provideRouter([]),
      {provide:ActivatedRoute, useValue:{snapshot:{paramMap:convertToParamMap({campaignId:'2', sessionId:'3', accessToken:'test'}), queryParamMap:convertToParamMap({})}}},
      {provide:CampaignConfigurationRegistryService, useValue:{getConfiguration:()=>({id:'2', name:'Test'})}},
      {provide:RestRequestApiService, useValue:{getLatest:()=>of(null)}}]});
    const fixture = TestBed.createComponent(PlayerPortal);
    const http = TestBed.inject(HttpTestingController);
    const state = {id:1, revision:42, participating:true, campaign:{id:2, configurationKey:'strahd'}, session:{id:3, name:'Session', status:'live'},
      levelUpAllowed:false, spells:[], activeEffects:[], concentration:{id:'cast-1', spellId:12, name:'Bénédiction'}, updatedAt:'today',
      character:{id:1, slug:'test', name:'Test', type:'player', totalLevel:1, hitPoints:{maximumValue:10}, classSummary:[], progressions:[],
        abilities:[], feats:[], actions:[], features:[], resources:[], proficiencyBonus:2, definition:{}},
      state:{hitPoints:{current:10, temporary:0}, hitDice:[], progressions:[], resources:[]}};
    http.expectOne('/api/public/characters/test').flush(state); fixture.detectChanges(); await fixture.whenStable();
    const card = fixture.nativeElement.querySelector('app-character-concentration');
    expect(card.textContent).toContain('Bénédiction');
    card.querySelector('button').click(); fixture.detectChanges();
    expect(card.querySelector('button').disabled).toBe(true);
    const request = http.expectOne('/api/public/characters/test/concentration/cast-1');
    expect(request.request.method).toBe('DELETE');
    request.flush({...state, revision:43, concentration:null}); fixture.detectChanges(); await fixture.whenStable();
    expect(card.querySelector('section')).toBeNull();
    http.expectNone(request => request.method === 'PATCH');
    http.expectNone('/api/public/characters/test');
    fixture.destroy(); http.verify({ignoreCancelled:true});
  });
});
