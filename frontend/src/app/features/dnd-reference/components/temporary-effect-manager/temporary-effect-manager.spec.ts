import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it } from 'vitest';
import { REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';
import { TemporaryEffectManager } from './temporary-effect-manager';
import { EffectEntry } from './effect-editor.model';
import { EffectModifiers } from './tabs/modifiers';
import { ReferenceIconPicker } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';

const linked: EffectEntry = {key:'fixture', version:3, enabled:true, sourceType:'spell', sourceId:17, sourceName:'Sort de fixture',
  definition:{name:'Protection', target:'character', durationLabel:'10 minutes', concentration:true, stackingPolicy:'coexist',
    modifiers:[{key:'armor',type:'armor-class-bonus',value:2}], equipmentConditions:[], endOnShortRest:false, endOnLongRest:false,
    informationalBenefits:['Premier paragraphe.\nSeconde ligne.', 'Autre paragraphe.'],
    spellApplication:{importKey:'fixture:ward',baseLevel:1,maximumTargets:1,additionalTargetsPerLevel:0}}};
const library='/api/reference/official/temporary-effects/editor';
function button(root:HTMLElement, name:string):HTMLButtonElement {
  const found=Array.from(root.querySelectorAll('button')).find(b=>b.textContent?.trim()===name);
  expect(found).toBeDefined(); return found!;
}
async function setup(entry=linked, canEdit=true, custom=false){
  TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting(),{provide:REFERENCE_VIEW_ORIGIN,useValue:custom?'CUSTOM':'OFFICIAL'}]});
  const fixture=TestBed.createComponent(TemporaryEffectManager); fixture.detectChanges();
  const http=TestBed.inject(HttpTestingController);
  const url=custom?library.replace('official','custom'):library;
  http.expectOne(url).flush({items:[structuredClone(entry)],canEdit}); await fixture.whenStable(); fixture.detectChanges();
  return {fixture,http,url,root:fixture.nativeElement as HTMLElement};
}
afterEach(()=>{TestBed.inject(HttpTestingController).verify();TestBed.resetTestingModule();});
describe('Effect description and associated version editing',()=>{
  it('saves an icon separately from the mechanical definition and restores spell inheritance on removal',async()=>{
    const inherited={id:5,name:'Sort',category:'spell',url:'/spell.png'};
    const own={id:9,name:'Effet',category:'condition',url:'/effect.png'};
    const {fixture,http,root}=await setup({...linked,iconId:null,inheritedIcon:inherited,iconUrl:inherited.url,iconSource:'spell'});
    expect(root.textContent).toContain('Icône héritée du sort');
    const picker=fixture.debugElement.query(By.directive(ReferenceIconPicker)).componentInstance as ReferenceIconPicker;
    picker.selection.emit(own);
    const request=http.expectOne(library+'/fixture/icon');expect(request.request.method).toBe('PATCH');
    expect(request.request.body).toEqual({iconId:9,expectedIconId:null,expectedVersion:3});
    request.flush({iconId:9,icon:own,inheritedIcon:inherited,iconUrl:own.url,iconSource:'effect'});await fixture.whenStable();fixture.detectChanges();
    expect(root.textContent).toContain('Icône personnalisée');
    picker.selection.emit(null);http.expectOne(library+'/fixture/icon').flush({iconId:null,icon:null,inheritedIcon:inherited,iconUrl:inherited.url,iconSource:'spell'});await fixture.whenStable();fixture.detectChanges();
    expect(root.textContent).toContain('Icône héritée du sort');http.expectNone(r=>r.method==='PUT');
    expect(button(root,'Enregistrer').disabled).toBe(true);
  });
  it('accepts 5000 Unicode characters globally and explicitly blocks 5001 without truncating newlines',async()=>{
    const {fixture,http,root}=await setup();
    const input=root.querySelector('textarea')!;
    const text='é'.repeat(4996)+'\n\n\n🪄';
    input.value=text+'x';input.dispatchEvent(new Event('input'));await fixture.whenStable();fixture.detectChanges();
    expect(root.querySelector('[role=alert]')?.textContent).toContain('5 000 caractères au total');
    expect(button(root,'Enregistrer').disabled).toBe(true);http.expectNone(r=>r.method==='PUT');
    input.value=text;input.dispatchEvent(new Event('input'));await fixture.whenStable();fixture.detectChanges();
    expect(root.querySelector('[role=alert]')).toBeNull();button(root,'Enregistrer').click();
    const req=http.expectOne(library+'/fixture/spell');expect(req.request.body.definition.informationalBenefits).toEqual([text]);
    req.flush({...linked,version:4,definition:req.request.body.definition});
  });
  it('saves and reloads multiline paragraphs without losing line breaks while typing',async()=>{
    const {fixture,http,root}=await setup();
    const input=root.querySelector('app-effect-general textarea') as HTMLTextAreaElement;
    expect(input.value).toBe(linked.definition.informationalBenefits!.join('\n\n'));
    for(const text of ['Nouvelle ligne\n','Nouvelle ligne\n\n','Nouvelle ligne\n\nSuite.']){
      input.value=text;input.dispatchEvent(new Event('input'));await fixture.whenStable();fixture.detectChanges();expect(input.value).toBe(text);
    }
    button(root,'Enregistrer').click();
    const req=http.expectOne(library+'/fixture/spell');expect(req.request.method).toBe('PUT');
    expect(req.request.body.expectedVersion).toBe(3);expect(req.request.body.enabled).toBeUndefined();
    expect(req.request.body.definition.informationalBenefits).toEqual(['Nouvelle ligne\n\nSuite.']);
    const saved={...linked,version:4,definition:req.request.body.definition};req.flush(saved);await fixture.whenStable();fixture.detectChanges();
    button(root,'Recharger la bibliothèque').click();http.expectOne(library).flush({items:[saved],canEdit:true});await fixture.whenStable();fixture.detectChanges();
    expect((root.querySelector('textarea') as HTMLTextAreaElement).value).toBe('Nouvelle ligne\n\nSuite.');
    expect(root.textContent).toContain('Version 4');
  });
  it.each([false,true])('allows informative independent drafts in the permitted catalogue (custom=%s)',async custom=>{
    const draft:EffectEntry={...linked,sourceType:'standalone',sourceId:null,enabled:false,definition:{...linked.definition,modifiers:[],informationalBenefits:[]}};
    const {fixture,http,url,root}=await setup(draft,true,custom);
    const input=root.querySelector('textarea')!;input.value='Information seule';input.dispatchEvent(new Event('input'));await fixture.whenStable();fixture.detectChanges();
    button(root,'Enregistrer').click();const req=http.expectOne(url+'/fixture');
    expect(req.request.body.enabled).toBe(false);expect(req.request.body.definition.modifiers).toEqual([]);
    expect(req.request.body.definition.informationalBenefits).toEqual(['Information seule']);
    req.flush({...draft,version:4,definition:req.request.body.definition});await fixture.whenStable();fixture.detectChanges();
    button(root,'Modificateurs').click();fixture.detectChanges();expect(root.textContent).toContain('Aucun modificateur mécanique');
    expect(root.textContent).toContain('uniquement des informations');expect(root.querySelector('[role=alert]')).toBeNull();
  });
  it('edits linked modifiers but protects source, duration, targeting and concentration',async()=>{
    const {fixture,http,root}=await setup();
    expect(root.querySelector('app-effect-general input[type=checkbox]')).toBeNull();
    button(root,'Activation').click();await fixture.whenStable();fixture.detectChanges();
    expect((root.querySelector('select[ng-reflect-model], app-effect-activation select') as HTMLSelectElement).disabled).toBe(true);
    expect(root.querySelector('app-effect-activation')?.textContent).toContain('Concentration : Oui');
    button(root,'Durée et fin').click();await fixture.whenStable();fixture.detectChanges();
    expect((root.querySelector('app-effect-duration input') as HTMLInputElement).disabled).toBe(true);
    expect((root.querySelector('app-effect-duration textarea') as HTMLTextAreaElement).disabled).toBe(false);
    button(root,'Modificateurs').click();fixture.detectChanges();button(root,'Modifier').click();fixture.detectChanges();
    const modifiers=fixture.debugElement.query(By.directive(EffectModifiers)).componentInstance as EffectModifiers;
    expect(modifiers.editing()).not.toBeNull();modifiers.apply([{key:'armor',type:'armor-class-bonus',value:3}]);fixture.detectChanges();
    button(root,'Enregistrer').click();const req=http.expectOne(library+'/fixture/spell');
    expect(req.request.body.definition.modifiers[0].value).toBe(3);
    expect(req.request.body.definition.spellApplication).toEqual(linked.definition.spellApplication);
    expect(req.request.body.definition.durationLabel).toBe('10 minutes');
    req.flush({...linked,version:4,definition:req.request.body.definition});
  });
  it('keeps official definitions read-only without administrator permissions',async()=>{
    const {fixture,http,root}=await setup(linked,false);
    expect((root.querySelector('textarea') as HTMLTextAreaElement).disabled).toBe(true);
    expect(Array.from(root.querySelectorAll('button')).some(b=>b.textContent?.trim()==='Enregistrer')).toBe(false);
    button(root,'Modificateurs').click();fixture.detectChanges();
    expect(root.querySelector('.modifier-actions')).toBeNull();http.expectNone(r=>r.method!=='GET');
  });
  it('retains the unsaved draft after a concurrent edit is rejected',async()=>{
    const {fixture,http,root}=await setup();const input=root.querySelector('textarea')!;
    input.value='Mon brouillon';input.dispatchEvent(new Event('input'));await fixture.whenStable();fixture.detectChanges();
    button(root,'Enregistrer').click();http.expectOne(library+'/fixture/spell').flush({message:'Définition modifiée : rechargez le formulaire.'},{status:409,statusText:'Conflict'});
    await fixture.whenStable();fixture.detectChanges();expect(input.value).toBe('Mon brouillon');
    expect(root.textContent).toContain('Définition modifiée');expect(root.textContent).toContain('Version 3');
  });
});
