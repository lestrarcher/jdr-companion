import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { SpellCastDialog } from './spell-cast-dialog';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';
import type { PlayerSpell } from '@core/services/character-session-state-api.service';

installNativeDialogStub();
afterEach(() => TestBed.resetTestingModule());
describe('Catalogue-driven informational spell targets', () => {
  it('casts a personal effect without requesting a recipient', () => {
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
    const f = TestBed.createComponent(SpellCastDialog);
    const spell: PlayerSpell = {spellId:93,key:'acquisition:93',name:'Effet personnel',level:1,school:'abjuration',source:'Classe',sourceType:'class',known:true,prepared:true,inSpellbook:false,
      castingAbility:'wisdom',spellSaveDc:13,spellAttackBonus:5,temporaryEffect:{key:'fixture-self',target:'self',targeting:{baseLevel:1,maximumTargets:1,additionalTargetsPerLevel:0}},
      castingAvailability:{sourceKey:'acquisition:93',policyId:null,status:'available',reason:null,methods:[{kind:'standard-slot',castingLevel:1,poolSlug:'spell-slot-1',cost:1,status:'available',reason:null}]}};
    f.componentRef.setInput('spell',spell); f.componentRef.setInput('sources',[spell]); f.componentRef.setInput('accessToken','hero'); f.detectChanges();
    const c=f.componentInstance; const emit=vi.spyOn(c.confirmed,'emit');
    expect(c.hasTargets()).toBe(false); expect(c.canConfirm()).toBe(true); c.confirm();
    expect(emit).toHaveBeenCalledWith({sourceKey:'acquisition:93',method:'standard-slot',castingLevel:1});
    TestBed.inject(HttpTestingController).verify();
  });
  it('uses the level-two base offset for one target plus one per higher slot and rejects too many recipients',()=>{
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
    const f=TestBed.createComponent(SpellCastDialog);
    const spell:PlayerSpell={spellId:92,key:'acquisition:92',name:'Entrave de fixture',level:2,school:'enchantment',source:'Classe',sourceType:'class',known:true,prepared:true,inSpellbook:false,
      castingAbility:'wisdom',spellSaveDc:13,spellAttackBonus:5,temporaryEffect:{key:'fixture-binding',targeting:{baseLevel:2,maximumTargets:1,additionalTargetsPerLevel:1}},
      castingAvailability:{sourceKey:'acquisition:92',policyId:null,status:'available',reason:null,methods:[2,3,4,9].map(castingLevel=>({kind:'standard-slot',castingLevel,poolSlug:`spell-slot-${castingLevel}`,cost:1,status:'available',reason:null}))}};
    f.componentRef.setInput('spell',spell);f.componentRef.setInput('sources',[spell]);f.componentRef.setInput('accessToken','hero');f.detectChanges();
    const http=TestBed.inject(HttpTestingController);http.expectOne('/api/public/characters/hero/action-targets').flush({targets:Array.from({length:9},(_,i)=>({id:i+1,name:`Cible ${i+1}`}))});f.detectChanges();
    const c=f.componentInstance;const emit=vi.spyOn(c.confirmed,'emit');
    for(const level of [2,3,4,9]){
      c.select(c.options().find(o=>o.method.castingLevel===level)!.key);
      c.targetIds.set(Array.from({length:level},(_,i)=>i+1));f.detectChanges();expect(c.maximumTargets()).toBe(level-1);expect(c.canConfirm()).toBe(false);
      c.targetIds.set(c.targetIds().slice(0,level-1));f.detectChanges();expect(c.canConfirm()).toBe(true);c.confirm();
      expect(emit).toHaveBeenLastCalledWith(expect.objectContaining({castingLevel:level,targetCharacterIds:c.targetIds()}));
    }
    c.select(c.options().find(o=>o.method.castingLevel===2)!.key);f.detectChanges();expect(c.canConfirm()).toBe(false);http.verify();
  });
  it('keeps a configured single-target effect limited to one recipient at every slot level', () => {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    const f = TestBed.createComponent(SpellCastDialog);
    const spell: PlayerSpell = {
      spellId: 91, key: 'acquisition:91', name: 'Protection configurable', level: 1,
      school: 'abjuration', source: 'Classe', sourceType: 'class', known: true, prepared: true,
      inSpellbook: false, castingAbility: 'wisdom', spellSaveDc: 13, spellAttackBonus: 5,
      temporaryEffect: {key: 'official-fixture-ward', targeting: {baseLevel: 1, maximumTargets: 1, additionalTargetsPerLevel: 0}},
      castingAvailability: {sourceKey: 'acquisition:91', policyId: null, status: 'available', reason: null,
        methods: [1, 2, 9].map(castingLevel => ({kind: 'standard-slot', castingLevel,
          poolSlug: `spell-slot-${castingLevel}`, cost: 1, status: 'available', reason: null}))},
    };
    f.componentRef.setInput('spell', spell);
    f.componentRef.setInput('sources', [spell]);
    f.componentRef.setInput('accessToken', 'hero');
    f.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/public/characters/hero/action-targets').flush({targets: [{id: 1, name: 'Moi'}, {id: 2, name: 'Autre personnage'}]});
    f.detectChanges();
    const c = f.componentInstance;
    const emit = vi.spyOn(c.confirmed, 'emit');
    for (const level of [1, 2, 9]) {
      c.select(c.options().find(o => o.method.castingLevel === level)!.key);
      c.targetIds.set([]); f.detectChanges();
      expect(c.maximumTargets()).toBe(1);
      expect(c.canConfirm()).toBe(true);
      c.confirm();
      expect(emit).toHaveBeenLastCalledWith(expect.objectContaining({castingLevel:level,targetCharacterIds:[]}));
      c.targetIds.set([1, 2]); f.detectChanges();
      expect(c.canConfirm()).toBe(false);
      for (const recipient of [1, 2]) {
        c.targetIds.set([recipient]); f.detectChanges();
        expect(c.canConfirm()).toBe(true);
        c.confirm();
        expect(emit).toHaveBeenLastCalledWith({sourceKey: 'acquisition:91', method: 'standard-slot', castingLevel: level, targetCharacterIds: [recipient]});
      }
    }
    expect(f.nativeElement.querySelector('#spell-cast-hit-point-roll')).toBeNull();
    http.verify();
  });

  it('uses the existing picker with dynamic limits, self selection and no HP roll', () => {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    const f = TestBed.createComponent(SpellCastDialog);
    const spell: PlayerSpell = {spellId: 7, key: 'feature:7', name: 'Bénédiction', level: 1, school: 'enchantment', source: 'Capacité', sourceType: 'feature',
      known: true, prepared: true, inSpellbook: false, castingAbility: 'wisdom', spellSaveDc: 13, spellAttackBonus: 5,
      temporaryEffect: {key: 'bless', targeting: {baseLevel: 1, maximumTargets: 3, additionalTargetsPerLevel: 1}},
      castingAvailability: {sourceKey: 'feature:7', policyId: null, status: 'available', reason: null,
        methods: [1,2,3].map(castingLevel => ({kind: 'standard-slot', castingLevel, poolSlug: `spell-slot-${castingLevel}`, cost: 1, status: 'available', reason: null}))}};
    f.componentRef.setInput('spell', spell); f.componentRef.setInput('sources', [spell]); f.componentRef.setInput('accessToken', 'hero'); f.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/public/characters/hero/action-targets').flush({targets: [1,2,3,4,5].map(id => ({id, name: id === 1 ? 'Moi' : `Allié ${id}`}))}); f.detectChanges();
    const c = f.componentInstance;
    for (const [level, maximum] of [[1,3], [2,4], [3,5]]) {
      c.select(c.options().find(o => o.method.castingLevel === level)!.key); f.detectChanges();
      expect(c.maximumTargets()).toBe(maximum);
      const inputs = f.nativeElement.querySelectorAll('app-spell-target-picker input') as NodeListOf<HTMLInputElement>;
      for (let i = 0; i < maximum; i++) if (!inputs[i].checked) inputs[i].click();
      f.detectChanges(); expect(c.targetIds()).toHaveLength(maximum); expect(c.targetIds()).toContain(1);
      expect(c.canConfirm()).toBe(true);
    }
    c.select(c.options().find(o => o.method.castingLevel === 1)!.key); f.detectChanges();
    expect(c.canConfirm()).toBe(false); expect(f.nativeElement.textContent).toContain('au maximum 3 bénéficiaires');
    c.select(c.options().find(o => o.method.castingLevel === 3)!.key); f.detectChanges();
    const emit = vi.spyOn(c.confirmed, 'emit'); c.confirm();
    expect(emit).toHaveBeenCalledWith(expect.objectContaining({castingLevel: 3, targetCharacterIds: [1,2,3,4,5]}));
    expect(emit.mock.calls[0][0]).not.toHaveProperty('hitPointRoll');
    expect(f.nativeElement.querySelector('#spell-cast-hit-point-roll')).toBeNull();
    http.verify();
  });
});
