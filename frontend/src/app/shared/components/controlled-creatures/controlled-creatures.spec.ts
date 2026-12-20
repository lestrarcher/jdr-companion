import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import type { ControlledCreature, ControlledCreatureGroup, ControlledCreatureOption, ControlledCreatureProfile } from '../../../core/models/controlled-creature.model';
import { ControlledCreatures } from './controlled-creatures';

const profile: ControlledCreatureProfile = {
  id: 7, slug:'loup',name:'Loup',creatureType:'beast',creatureSubtypes:[],challengeRating:'1/4',imageUrl:null,
  statBlock:{armorClass:13,hitPoints:11,hitDice:'2d8+2',abilities:{str:12,dex:15,con:12,int:3,wis:12,cha:6},speed:{walk:12}},
  naturalWeapons:[{name:'Morsure',attackBonus:4,description:'Test',damageComponents:[{dice:'2d4+2',type:'perforants'}]}],
  features:[{id:1,name:'Tactique de groupe',description:'Test'}],
};
const option: ControlledCreatureOption = {...profile, armorClass:13,hitPoints:11,hitDice:'2d8+2'};
const individual = (id: number, name: string): ControlledCreature => ({
  id,referenceId:7,name,appearance:null,personality:null,presence:'present',control:'player',
  hitPoints:{current:11,maximum:11,temporary:0},canEdit:true,canSetPresence:false,canSetControl:false,canEnd:true,
});
function group(revision=1): ControlledCreatureGroup {
  return {id:5,name:'Loups invoqués',kind:'summon',revision,source:{type:'manual',label:'Attribution MJ',key:null,castId:null,castingLevel:null},
    concentrationId:null,durationMinutes:60,createdAt:'2026-12-18T21:00:00Z',endedAt:null,
    profiles:[profile],creatures:[individual(10,'Loup 1'),individual(11,'Loup 2')],canEnd:true};
}
const playerUrl = '/api/public/characters/token/controlled-creatures';
const gmUrl = '/api/characters/3/controlled-creatures';

describe('Controlled creatures panel', () => {
  let fixture: ComponentFixture<ControlledCreatures>;
  let http: HttpTestingController;
  // Access protected template methods only in tests to drive commands without browser form timing.
  let panel: any;
  beforeEach(() => {
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
    http = TestBed.inject(HttpTestingController);
  });
  afterEach(() => { fixture?.destroy(); http.verify({ignoreCancelled:true}); });
  function mount(gm=false) {
    fixture = TestBed.createComponent(ControlledCreatures); panel = fixture.componentInstance;
    fixture.componentRef.setInput(gm ? 'characterId' : 'token',gm ? 3 : 'token');
    fixture.detectChanges();
    http.expectOne(gm ? gmUrl : playerUrl).flush({groups:[group()]});
    fixture.detectChanges();
  }

  it('shows independent HP and one selected stat block; does not fetch the MJ reference catalogue for a player', () => {
    mount();
    expect(fixture.nativeElement.querySelectorAll('.individual').length).toBe(2);
    fixture.nativeElement.querySelectorAll('.individual')[1].click(); fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.profile-sheet').length).toBe(1);
    expect(fixture.nativeElement.querySelector('.profile-sheet').textContent).toContain('Morsure');
    expect(fixture.nativeElement.querySelector('.profile-spells')).toBeNull();
    expect(fixture.nativeElement.querySelector('.detail-heading').textContent).toContain('Loup 2');
    expect(fixture.nativeElement.textContent).not.toContain('Attribuer des créatures');
    http.expectNone(playerUrl+'/references'); http.expectNone(gmUrl+'/references');
    panel.amount.set(3); panel.hpAction('damage');
    const req = http.expectOne(playerUrl+'/5/creatures/11/actions');
    expect(req.request.method).toBe('POST');
    expect(req.request.body).toEqual({action:'damage',amount:3,revision:1});
    const updated = group(2); updated.creatures[1].hitPoints!.current = 8;
    req.flush({group:updated}); fixture.detectChanges();
    expect(panel.groups()[0].creatures.map((c:ControlledCreature)=>c.hitPoints?.current)).toEqual([11,8]);
    expect(panel.amount()).toBeNull();
  });

  it('renders the complete creature sheet, spells and management actions in practical order', () => {
    mount(); panel.choose(group(),group().creatures[0]); panel.reload();
    const updated = group();
    updated.profiles = [{...profile, statBlock:{...profile.statBlock,size:'Large',senses:{darkvision:36,passive_perception:15},
      proficiencies:[{proficiency:{index:'saving-throw-strength'},value:5},{proficiency:{index:'skill-perception'},value:4}],
      damage_resistances:['Froid, Feu, Foudre'],damageImmunities:['poison'],damageVulnerabilities:['radiant'],conditionImmunities:['poisoned'],languages:['abyssal']},
      spells:[{grantId:7,featureId:1,id:20,name:'Sort test',level:2,castingAbility:'WIS',castingTime:'1 action',range:'soi',duration:'1 minute',
        concentration:true,description:'Description magique.',higherLevels:null,usage:{kind:'limited',maximum:2,recharge:'long-rest'}}]}];
    http.expectOne(playerUrl).flush({groups:[updated]}); fixture.detectChanges();
    const detail = fixture.nativeElement.querySelector('.detail-card') as HTMLElement;
    const sheet = detail.querySelector('.profile-sheet') as HTMLElement;
    for (const label of ['FOR +5','Perception +4','Froid','Poison','Feu','Foudre','Radiant','Empoisonné','Abyssal','36 m','Sort test','2 utilisations / repos long']) {
      expect(sheet.textContent).toContain(label);
    }
    expect(sheet.textContent).not.toContain('PV de référence');
    const sections = Array.from(sheet.querySelectorAll('.profile-section'));
    expect(sections.map(section=>section.querySelector('h4')?.textContent?.trim() ?? null))
      .toEqual([null,'Attaques et actions','Capacités','Sorts']);
    const facts = sheet.querySelector('.profile-facts')!;
    expect(Array.from(facts.querySelectorAll('.stat-line b')).map(label=>label.textContent?.trim()))
      .toEqual(['Déplacement :','Sens :','Jets de sauvegarde :','Compétences :','Immunités aux états :','Langues :']);
    expect(facts.textContent).toContain('Perception +4');
    expect(facts.querySelector('app-damage-affinities')).not.toBeNull();
    expect(sheet.querySelector('.profile-attacks .rule')?.textContent).toContain('Morsure');
    expect(sheet.querySelector('.profile-traits .rule')?.textContent).toContain('Tactique de groupe');
    expect(sheet.querySelector('.profile-spells details summary')?.textContent).toContain('Sort test');
    expect(sheet.querySelectorAll('app-damage-affinities li').length).toBe(5);
    expect(sheet.querySelectorAll('app-damage-affinities .resistance').length).toBe(3);
    expect(sheet.querySelector('app-damage-affinities .immunity')).not.toBeNull();
    expect(sheet.querySelector('app-damage-affinities .vulnerability')).not.toBeNull();
    expect(sheet.textContent).not.toContain('Résistances aux dégâts :');
    expect(detail.querySelector('.rename-actions')!.compareDocumentPosition(detail.querySelector('.vitals')!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(sheet.compareDocumentPosition(detail.querySelector('.end-actions')!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(detail.querySelector('summary')?.textContent).toContain('Sort test');
    expect(detail.querySelector('.spell-details')?.textContent).toContain('Description magique.');
    http.expectNone(req=>req.url.includes('/spells'));
  });

  it('shows the shepherd bonus and applies guardian healing to the selected creature only', () => {
    mount(); panel.choose(group(),group().creatures[0]); panel.reload();
    const updated = group();
    updated.profiles = [{...profile,shepherd:{bonusHitPoints:4,guardianHealing:5}}];
    updated.creatures[0].hitPoints = {current:7,maximum:15,temporary:0};
    http.expectOne(playerUrl).flush({groups:[updated]}); fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('+4 PV inclus');
    expect(fixture.nativeElement.textContent).toContain('comptent comme magiques');
    const button = Array.from(fixture.nativeElement.querySelectorAll('button') as NodeListOf<HTMLButtonElement>)
      .find(b=>b.textContent?.includes('Esprit gardien (+5 PV)'))!;
    expect(button.disabled).toBe(false);
    button.click();
    const req = http.expectOne(playerUrl+'/5/creatures/10/actions');
    expect(req.request.body).toEqual({action:'heal',amount:5,revision:1});
    updated.revision = 2;
    updated.creatures[0].hitPoints.current = 12;
    req.flush({group:updated}); fixture.detectChanges();
    expect(panel.groups()[0].creatures.map((c:ControlledCreature)=>c.hitPoints?.current)).toEqual([12,11]);
  });

  it('cancels the old read and refreshes on conflict without resending damage', () => {
    mount(); panel.choose(group(),group().creatures[0]); panel.reload();
    const old = http.expectOne(playerUrl);
    panel.amount.set(2); panel.hpAction('damage');
    expect(old.cancelled).toBe(true);
    http.expectOne(playerUrl+'/5/creatures/10/actions').flush({message:'stale'},{status:409,statusText:'Conflict'});
    const updated = group(3); updated.creatures[0].hitPoints!.current = 6;
    http.expectOne(playerUrl).flush({groups:[updated]});
    fixture.detectChanges();
    expect(panel.commandError()).toContain('modifié');
    expect(panel.groups()[0].revision).toBe(3);
    http.expectNone(req=>req.method==='POST');
  });

  it('clears inaccessible profiles and prevents mutations on a loss of control', () => {
    mount(); panel.choose(group(),group().creatures[0]); panel.reload();
    const updated = group(2);
    updated.creatures[0] = {...updated.creatures[0],referenceId:null,hitPoints:null,control:'independent',canEdit:false,canEnd:false};
    updated.canEnd = false;
    http.expectOne(playerUrl).flush({groups:[updated]}); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.detail-card .profile-sheet')).toBeNull();
    expect(fixture.nativeElement.querySelector('.detail-card .vitals')).toBeNull();
    expect(panel.selection()).toBeNull();
    expect(fixture.nativeElement.querySelectorAll('.group-list .individual').length).toBe(1);
    expect(fixture.nativeElement.textContent).not.toContain('Loup 1');
    expect(fixture.nativeElement.textContent).not.toContain('Hors de votre contrôle');
    panel.amount.set(3); panel.hpAction('damage');
    panel.confirmEnd(updated);
    expect(panel.confirmation()).toBeNull();
    http.expectNone(req=>req.method==='POST');
  });

  it('reports the player tab unavailable when all surviving creatures are outside their control', () => {
    mount();
    let available: boolean | undefined;
    panel.activeGroupsChanged.subscribe((value: boolean) => available = value);
    panel.reload();
    const released = group(2);
    released.creatures = released.creatures.map(creature=>({...creature,referenceId:null,hitPoints:null,
      control:'independent' as const,canEdit:false,canEnd:false}));
    released.canEnd = false;
    http.expectOne(playerUrl).flush({groups:[released]}); fixture.detectChanges();
    expect(available).toBe(false);
    expect(fixture.nativeElement.querySelectorAll('.individual').length).toBe(0);
    expect(fixture.nativeElement.textContent).not.toContain('Loup 1');
    expect(fixture.nativeElement.textContent).toContain('Aucun compagnon ni invocation active');
  });

  it('prevents commands when the shell is readonly and requires confirmation for an end action', () => {
    mount(); panel.choose(group(),group().creatures[0]);
    fixture.componentRef.setInput('readOnly',true); fixture.detectChanges();
    panel.amount.set(3); panel.hpAction('heal'); panel.confirmEnd(group());
    http.expectNone(req=>req.method==='POST');
    fixture.componentRef.setInput('readOnly',false); fixture.detectChanges();
    panel.confirmEnd(group());
    http.expectNone(req=>req.method==='POST');
    panel.finishEnd();
    const request = http.expectOne(playerUrl+'/5/end');
    expect(request.request.body).toEqual({revision:1});
    request.flush({group:{...group(2),endedAt:'2026-12-18T21:20:00Z'}});
    expect(panel.groups()).toEqual([]);
  });

  it('invalidates an end confirmation when an external update arrives', () => {
    mount(); panel.confirmEnd(group()); panel.reload();
    http.expectOne(playerUrl).flush({groups:[group(2)]});
    panel.finishEnd();
    expect(panel.confirmation()).toBeNull();
    http.expectNone(req=>req.method==='POST');
  });

  it('loads reference choices only when needed and reuses the creation ID after an uncertain response', () => {
    mount(true);
    http.expectNone(gmUrl+'/references');
    panel.openCreation();
    http.expectOne(gmUrl+'/references').flush({references:[option]});
    panel.draft.name='Mes loups'; panel.draft.sourceLabel='Attribution MJ'; panel.draft.entries[0].referenceId=7;
    panel.draft.entries[0].quantity=2; panel.submitCreation();
    const first = http.expectOne({url:gmUrl,method:'POST'});
    const requestId = first.request.body.requestId;
    expect(first.request.body.entries).toEqual([{referenceId:7,quantity:2,control:'player'}]);
    first.flush({}, {status:503,statusText:'Unavailable'});
    http.expectOne(gmUrl).flush({groups:[group()]});
    panel.submitCreation();
    const retry = http.expectOne({url:gmUrl,method:'POST'});
    expect(retry.request.body.requestId).toBe(requestId);
    retry.flush({group:{...group(),id:6},replayed:true});
    expect(panel.creationOpen()).toBe(false);
  });

  it('ignores a previous scope and clears selection when the character changes', () => {
    mount(true); panel.choose(group(),group().creatures[0]); panel.reload();
    const old = http.expectOne(gmUrl);
    fixture.componentRef.setInput('characterId',4); fixture.detectChanges();
    expect(old.cancelled).toBe(true);
    http.expectOne('/api/characters/4/controlled-creatures').flush({groups:[]});
    expect(panel.selection()).toBeNull();
    expect(panel.groups()).toEqual([]);
  });
});
