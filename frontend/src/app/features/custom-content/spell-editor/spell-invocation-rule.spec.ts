import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import type { SpellInvocationConfiguration } from '@core/models/spell-invocation.model';
import { SpellInvocationRuleEditor } from './spell-invocation-rule';

const url='/api/reference/official/spells/4/invocation-rule';
const unloaded:SpellInvocationConfiguration={spellId:4,baseLevel:4,concentration:true,editable:true,fingerprint:'a'.repeat(64),rule:null,invalid:false};

describe('Spell invocation rule editor',()=>{
  let fixture:ComponentFixture<SpellInvocationRuleEditor>,http:HttpTestingController,editor:any;
  beforeEach(()=>{
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
    http=TestBed.inject(HttpTestingController);
  });
  afterEach(()=>{fixture?.destroy();http.verify({ignoreCancelled:true});});
  function mount(config=unloaded) {
    fixture=TestBed.createComponent(SpellInvocationRuleEditor);editor=fixture.componentInstance;
    fixture.componentRef.setInput('spell',{id:4,level:4,name:'Spell',origin:'OFFICIAL'});
    fixture.componentRef.setInput('scope','official');fixture.detectChanges();
    http.expectOne(url).flush(config);fixture.detectChanges();
  }
  it('saves an explicitly configured typed rule, not spell-name based data',()=>{
    mount();editor.configure();
    const draft=editor.draft;draft.durationMinutes=60;draft.concentrationEnd='manual';draft.zeroHp='end';
    Object.assign(draft.options[0],{key:'one-fiend',label:'Un démon',maximumChallengeRating:'5',challengeRatingPerLevel:1,
      creatureTypes:['fiend'],requiredSubtypesText:'demon',referenceSlugsText:'barlgura, autre-demon'});
    editor.save();
    const request=http.expectOne({method:'PUT',url});
    expect(request.request.body.expectedFingerprint).toBe(unloaded.fingerprint);
    const rule=request.request.body.rule;
    expect(rule.options[0]).toEqual({key:'one-fiend',label:'Un démon',quantity:1,maximumChallengeRating:'5',
      challengeRatingPerLevel:1,creatureTypes:['fiend'],requiredSubtypes:['demon'],referenceSlugs:['barlgura','autre-demon']});
    request.flush({...unloaded,rule,fingerprint:'b'.repeat(64)});
    fixture.detectChanges();expect(editor.dirty()).toBe(false);
    expect(fixture.nativeElement.textContent).toContain('Règle enregistrée');
    fixture.componentRef.setInput('spell',{id:4,level:4,name:'Spell renamed',origin:'OFFICIAL',hasInvocationRule:true});
    fixture.detectChanges();http.expectNone(url);
  });
  it('saves an explicit size budget and additive progression',()=>{
    mount();editor.configure();
    const option=editor.draft.options[0];
    option.label='Objets';option.quantity=10;option.quantityPerLevel=2;
    option.creatureTypes=['construct'];option.referenceSlugsText='tiny-object, huge-object';
    editor.setQuantityMode(option,'budget');
    editor.setSizeCost(option,'Huge',8); editor.setSizeCost(option,'Small',null);
    editor.save();
    const request=http.expectOne({method:'PUT',url});
    const rule=request.request.body.rule;
    expect(rule.options[0]).toMatchObject({quantity:10,quantityMode:'budget',quantityPerLevel:2,
      sizeCosts:{Tiny:1,Medium:2,Large:4,Huge:8},referenceSlugs:['tiny-object','huge-object']});
    expect(rule.options[0].sizeCosts.Small).toBeUndefined();
    request.flush({...unloaded,rule,fingerprint:'b'.repeat(64)});
    fixture.detectChanges();expect(editor.dirty()).toBe(false);
  });
  it('does not allow rule writes for readonly or unsaved spells',()=>{
    mount({...unloaded,editable:false});editor.configure();editor.save();expect(editor.draft).toBeNull();
    http.expectNone({method:'PUT',url});
  });
  it('reports a stale rule and does not repeat the write',()=>{
    mount();editor.configure();editor.save();
    http.expectOne({method:'PUT',url}).flush({message:'changed'},{status:409,statusText:'Conflict'});
    expect(editor.error()).toContain('modifiée ailleurs');
    http.expectNone({method:'PUT',url});
  });
});
