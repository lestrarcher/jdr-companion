import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PlayerSpell } from '@core/services/character-session-state-api.service';
import { SpellCastingAvailability } from '@core/models/spell-cast.model';
import { SpellCastDialog } from './spell-cast-dialog';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';

installNativeDialogStub();

const method = (kind: 'standard-slot' | 'pact-slot' | 'ritual' | 'cantrip', castingLevel: number): SpellCastingAvailability['methods'][number] =>
  ({ kind, castingLevel, status: 'available', reason: null, cost: ['ritual', 'cantrip'].includes(kind) ? 0 : 1,
    poolSlug: kind === 'pact-slot' ? 'warlock-pact-slots' : kind === 'standard-slot' ? `spell-slot-${castingLevel}` : null });
function spell(key = 'acquisition:1', methods = [method('standard-slot', 1)]): PlayerSpell {
  return { key, spellId: 1, policyId: 1, name: 'Sort partagé', level: 1, school: 'abjuration', source: key, sourceType: 'class',
    known: true, prepared: true, inSpellbook: false, castingAbility: 'intelligence', spellSaveDc: 13, spellAttackBonus: 5,
    details: { description: 'Description', higherLevels: null, castingTime: '1 action', range: '18 m', duration: '1 minute',
      verbal: true, somatic: true, material: false, materialDescription: null, concentration: false, ritual: false },
    castingAvailability: { sourceKey: key, policyId: 1, status: 'available', reason: null, methods } };
}
function setup(sources = [spell()]) {
  const fixture = TestBed.createComponent(SpellCastDialog);
  fixture.componentRef.setInput('spell', sources[0]); fixture.componentRef.setInput('sources', sources);
  fixture.componentRef.setInput('school', 'Abjuration'); fixture.detectChanges();
  return { fixture, c: fixture.componentInstance };
}
afterEach(() => TestBed.resetTestingModule());
describe('Shared casting dialog', () => {
  it('requires a current invocation selection before confirmation and sends physical rolls',()=>{
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
    const http=TestBed.inject(HttpTestingController);
    const entry=spell('acquisition:4',[method('pact-slot',4)]);
    entry.details!.hasInvocationRule=true;
    const fixture=TestBed.createComponent(SpellCastDialog),c=fixture.componentInstance;
    fixture.componentRef.setInput('spell',entry);fixture.componentRef.setInput('sources',[entry]);
    fixture.componentRef.setInput('accessToken','token');fixture.detectChanges();
    const request=http.expectOne('/api/public/characters/token/spells/invocation-options');
    expect(request.request.body).toEqual({sourceKey:'acquisition:4',method:'pact-slot',castingLevel:4});
    expect(c.canConfirm()).toBe(false);
    const preview={fingerprint:'a'.repeat(64),sourceKey:'acquisition:4',castingLevel:4,kind:'summon',durationMinutes:60,
      selectionMode:'player',concentrationEnd:'release',zeroHp:'end',canChoose:true,selection:null,
      options:[{key:'one',label:'Une créature',quantity:1,maximumChallengeRating:'5',references:[
        {id:8,name:'Démon de test',creatureType:'fiend',creatureSubtypes:['demon'],challengeRating:'5',armorClass:15,hitPoints:11,hitDice:'2d8+2',imageUrl:'/api/public/characters/token/spells/invocation-images/8/1234567890/signed/thumbnail'},
        {id:9,name:'Démon sans image',creatureType:'fiend',creatureSubtypes:['demon'],challengeRating:'1/8',armorClass:9,hitPoints:9,hitDice:'2d6+2',imageUrl:null}
      ]}]};
    request.flush(preview);fixture.detectChanges();
    expect(c.canConfirm()).toBe(false);
    const fp = fixture.nativeElement.querySelector('[aria-label="Filtrer par FP"]') as HTMLSelectElement;
    expect(Array.from(fp.options, option => option.value)).toEqual(['', '5', '1/8']);
    fp.value = '1/8'; fp.dispatchEvent(new Event('change')); fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.invocation-picker .reference')).toHaveLength(1);
    expect(fixture.nativeElement.querySelector('.invocation-picker .reference strong').textContent).toContain('Démon sans image');
    fp.value = ''; fp.dispatchEvent(new Event('change')); fixture.detectChanges();
    const cards = fixture.nativeElement.querySelectorAll('.invocation-picker .reference') as NodeListOf<HTMLElement>;
    expect([...cards].map(card => card.querySelector('.identity-text strong')!.textContent!.trim()))
      .toEqual(['Démon de test','Démon sans image']);
    const image = cards[0].querySelector('img')!;
    expect(image.getAttribute('src')).toBe(preview.options[0].references[0].imageUrl);
    expect(cards[1].querySelector('img')!.getAttribute('src')).toBe('/assets/beast-placeholder.svg');
    image.dispatchEvent(new Event('error'));
    expect(image.getAttribute('src')).toBe('/assets/beast-placeholder.svg');
    fixture.nativeElement.querySelector('[aria-label="Ajouter Démon de test"]').click();fixture.detectChanges();
    expect(cards[0].classList.contains('reference--selected')).toBe(true);
    expect(cards[1].classList.contains('reference--selected')).toBe(false);
    fp.value = '1/8'; fp.dispatchEvent(new Event('change')); fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.invocation-picker .reference')).toHaveLength(2);
    expect(fixture.nativeElement.querySelector('.invocation-picker .reference--selected strong').textContent).toContain('Démon de test');
    expect(c.canConfirm()).toBe(true);
    const roll=fixture.nativeElement.querySelector('.invocation-picker .roll input') as HTMLInputElement;
    roll.value='1';roll.dispatchEvent(new Event('input'));fixture.detectChanges();expect(c.canConfirm()).toBe(false);
    roll.value='7';roll.dispatchEvent(new Event('input'));fixture.detectChanges();expect(c.canConfirm()).toBe(true);
    const done=vi.fn();c.confirmed.subscribe(done);c.confirm();
    expect(done).toHaveBeenLastCalledWith({sourceKey:'acquisition:4',method:'pact-slot',castingLevel:4,
      invocation:{fingerprint:preview.fingerprint,selection:{optionKey:'one',entries:[{referenceId:8,quantity:1,rolledHitPoints:[7]}]}}});
    const changed=spell('acquisition:4',[method('pact-slot',5)]);changed.details!.hasInvocationRule=true;
    fixture.componentRef.setInput('sources',[changed]);fixture.detectChanges();
    expect(c.canConfirm()).toBe(false);
    const next=http.expectOne('/api/public/characters/token/spells/invocation-options');
    expect(next.request.body.castingLevel).toBe(5);
    next.flush({...preview,castingLevel:5,fingerprint:'b'.repeat(64),canChoose:false,selectionMode:'gm',
      options:[{...preview.options[0],references:[]}]});
    fixture.detectChanges();expect(c.canConfirm()).toBe(false);
    expect(fixture.nativeElement.textContent).toContain('choix des créatures appartient au MJ');
    http.verify();
  });

  it('shows spirit variants and their scaled attacks without requesting physical HP rolls',()=>{
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
    const http=TestBed.inject(HttpTestingController);
    const entry=spell('acquisition:4',[method('pact-slot',4)]);
    entry.details!.hasInvocationRule=true;
    const fixture=TestBed.createComponent(SpellCastDialog),c=fixture.componentInstance;
    fixture.componentRef.setInput('spell',entry);fixture.componentRef.setInput('sources',[entry]);
    fixture.componentRef.setInput('accessToken','token');fixture.detectChanges();
    const request=http.expectOne('/api/public/characters/token/spells/invocation-options');
    const template={creatureType:'elemental',creatureSubtypes:[],challengeRating:null,armorClass:15,hitPoints:40,hitDice:null,imageUrl:null,
      spirit:{castingLevel:4,attackCount:2,spellAttackBonus:8,spellSaveDc:16}};
    const preview={fingerprint:'a'.repeat(64),sourceKey:'acquisition:4',castingLevel:4,kind:'summon',durationMinutes:60,
      selectionMode:'player',concentrationEnd:'end',zeroHp:'end',canChoose:true,selection:null,
      options:[{key:'one',label:'Un esprit',profileMode:'spirit',quantity:1,maximumChallengeRating:null,references:[
        {...template,id:8,name:'Esprit de brume',features:[{id:1,name:'Ailes de brume',description:'Vol'}]},
        {...template,id:9,name:'Esprit de pierre',features:[{id:2,name:'Peau de roche',description:'Protection'}],
          naturalWeapons:[{name:'Frappe',attackBonus:8,damageComponents:[{dice:'1d8+6',type:'force'}],description:''}]}
      ]}]};
    request.flush(preview);fixture.detectChanges();
    const cards=fixture.nativeElement.querySelectorAll('.invocation-picker .reference') as NodeListOf<HTMLElement>;
    expect(cards).toHaveLength(2);
    expect(cards[0].textContent).toContain('Ailes de brume');
    expect(cards[0].textContent).not.toContain('Peau de roche');
    expect(cards[1].textContent).toContain('Peau de roche');
    expect(cards[1].textContent).toContain('1d8+6');
    expect(cards[1].textContent).toContain('40 PV');
    expect(cards[1].textContent).not.toContain('PV moyens');
    fixture.nativeElement.querySelector('[aria-label="Ajouter Esprit de pierre"]').click();fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.invocation-picker .roll input')).toBeNull();
    expect(c.canConfirm()).toBe(true);
    const done=vi.fn();c.confirmed.subscribe(done);c.confirm();
    expect(done).toHaveBeenLastCalledWith({sourceKey:'acquisition:4',method:'pact-slot',castingLevel:4,
      invocation:{fingerprint:preview.fingerprint,selection:{optionKey:'one',entries:[{referenceId:9,quantity:1}]}}});
    http.verify();
  });

  it('enforces a mixed size budget and allows a partial selection',()=>{
    TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
    const http=TestBed.inject(HttpTestingController);
    const entry=spell('acquisition:4',[method('standard-slot',5)]);
    entry.level=5; entry.details!.hasInvocationRule=true;
    const fixture=TestBed.createComponent(SpellCastDialog),c=fixture.componentInstance;
    fixture.componentRef.setInput('spell',entry);fixture.componentRef.setInput('sources',[entry]);
    fixture.componentRef.setInput('accessToken','token');fixture.detectChanges();
    const ref={creatureType:'construct',creatureSubtypes:[],challengeRating:null,hitDice:null,imageUrl:null};
    const preview={fingerprint:'a'.repeat(64),sourceKey:'acquisition:4',castingLevel:5,kind:'summon',durationMinutes:1,
      selectionMode:'player',concentrationEnd:'end',zeroHp:'end',canChoose:true,selection:null,
      options:[{key:'objects',label:'Objets animés',quantity:10,quantityMode:'budget',maximumChallengeRating:null,references:[
        {...ref,id:8,name:'Objet TP',armorClass:18,hitPoints:20,selectionCost:1},
        {...ref,id:9,name:'Objet TG',armorClass:10,hitPoints:80,selectionCost:8}
      ]}]};
    http.expectOne('/api/public/characters/token/spells/invocation-options').flush(preview);fixture.detectChanges();
    const button=(label:string)=>fixture.nativeElement.querySelector('[aria-label="'+label+'"]') as HTMLButtonElement;
    expect(c.canConfirm()).toBe(false);
    button('Ajouter Objet TG').click();fixture.detectChanges();
    expect(c.canConfirm()).toBe(true);
    expect(button('Ajouter Objet TG').disabled).toBe(true);
    expect(fixture.nativeElement.querySelector('.selection-total').textContent).toContain('8 / 10');
    button('Ajouter Objet TP').click();fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.selection-total').textContent).toContain('9 / 10');
    button('Ajouter Objet TP').click();fixture.detectChanges();
    expect(button('Ajouter Objet TP').disabled).toBe(true);
    expect(fixture.nativeElement.querySelector('.selection-total').textContent).toContain('10 / 10');
    expect(fixture.nativeElement.querySelector('.invocation-picker .roll input')).toBeNull();
    const done=vi.fn();c.confirmed.subscribe(done);c.confirm();
    expect(done).toHaveBeenLastCalledWith({sourceKey:'acquisition:4',method:'standard-slot',castingLevel:5,
      invocation:{fingerprint:preview.fingerprint,selection:{optionKey:'objects',entries:[{referenceId:8,quantity:2},{referenceId:9,quantity:1}]}}});
    http.verify();
  });

  it('explains active effect restrictions for every casting method', () => {
    const entry = spell('rage', [method('standard-slot', 1), method('ritual', 1), method('cantrip', 0)]);
    for (const option of entry.castingAvailability!.methods) {
      option.status = 'unavailable'; option.reason = 'temporary_effect_spellcasting_blocked';
    }
    const {fixture, c} = setup([entry]);
    expect(c.options()).toHaveLength(0);
    expect(fixture.nativeElement.textContent).toContain('Un effet actif interdit le lancement de sorts.');
  });
  it('shows server-provided spellcasting values without inventing missing values', () => {
    const { fixture } = setup();
    const combatFacts = () => Array.from(
      fixture.nativeElement.querySelectorAll('.spell-facts .spell-combat-fact') as NodeListOf<HTMLElement>,
      fact => [fact.querySelector('dt')!.textContent!.trim(), fact.querySelector('dd')!.textContent!.trim()],
    );
    expect(combatFacts()).toEqual([['Bonus d’attaque', '+5'], ['DD de sauvegarde', '13']]);
    const partial = { ...spell(), spellAttackBonus: null };
    fixture.componentRef.setInput('spell', partial);
    fixture.componentRef.setInput('sources', [partial]);
    fixture.detectChanges();
    expect(combatFacts()).toEqual([['DD de sauvegarde', '13']]);
    const unknown = { ...spell(), spellSaveDc: null, spellAttackBonus: null };
    fixture.componentRef.setInput('spell', unknown);
    fixture.componentRef.setInput('sources', [unknown]);
    fixture.detectChanges();
    expect(combatFacts()).toEqual([]);
  });
  it('updates spellcasting values when selecting another source', () => {
    const first = spell('wizard');
    const second = { ...spell('bard'), policyId: 2, castingAbility: 'charisma', spellSaveDc: 16, spellAttackBonus: 8 };
    const { fixture, c } = setup([first, second]);
    const values = () => Array.from(
      fixture.nativeElement.querySelectorAll('.spell-facts .spell-combat-fact dd') as NodeListOf<HTMLElement>,
      value => value.textContent!.trim(),
    );
    c.selectSource('bard'); fixture.detectChanges();
    expect(values()).toEqual(['+8', '16']);
    c.selectSource('wizard'); fixture.detectChanges();
    expect(values()).toEqual(['+5', '13']);
  });

  it.each([['empowered','quickened'], ['quickened','empowered'], ['empowered','twinned']])('combines %s and %s and retains refreshes', (first, second) => {
    const entry = spell();
    entry.castingAvailability!.methods[0].metamagics = ['empowered','quickened','twinned','subtle'].map(key => ({
      key:`metamagic-${key}-spell`, name:key, cost:key === 'quickened' ? 2 : 1, poolSlug:'sorcery-points', status:'available', reason:null, playerChecks:[],
    }));
    const {fixture,c} = setup([entry]); const done = vi.fn(); c.confirmed.subscribe(done);
    fixture.componentRef.setInput('resources',[{id:'sorcery-points',currentValue:10}]);
    const keys = [first,second].map(key => `metamagic-${key}-spell`);
    keys.forEach(key => c.selectMetamagic(key)); fixture.detectChanges();
    expect(c.selectedMetamagics().map(option => option.key)).toEqual(keys);
    c.selectMetamagic('metamagic-subtle-spell'); expect(c.selectedMetamagics()).toHaveLength(2);
    const loading = structuredClone(entry); delete loading.castingAvailability!.methods[0].metamagics;
    fixture.componentRef.setInput('sources',[loading]); fixture.detectChanges();
    expect(c.selectedMetamagics()).toHaveLength(2); expect(c.canConfirm()).toBe(false);
    fixture.componentRef.setInput('sources',[structuredClone(entry)]); fixture.detectChanges();
    c.confirm(); expect(done).toHaveBeenLastCalledWith({sourceKey:entry.key,method:'standard-slot',castingLevel:1,metamagics:keys});
    fixture.componentRef.setInput('resources',[{id:'sorcery-points',currentValue:1}]); fixture.detectChanges();
    expect(c.canConfirm()).toBe(false); expect(c.selectedMetamagics()).toHaveLength(2);
    c.selectMetamagic(keys[0]); expect(c.selectedMetamagics().map(option => option.key)).toEqual([keys[1]]);
    c.selectMetamagic(keys[1]); expect(c.selectedMetamagics()).toEqual([]);
  });
  it('keeps selected metamagic across profile/resource refresh and incomplete availability, then submits it', () => {
    const entry = spell();
    entry.castingAvailability!.methods[0].metamagics = [{key:'metamagic-twinned-spell',name:'Sort jumelé',cost:1,
      poolSlug:'sorcery-points',status:'available',reason:null,playerChecks:[]}];
    const {fixture,c} = setup([entry]); const done = vi.fn(); c.confirmed.subscribe(done);
    c.selectMetamagic('metamagic-twinned-spell');
    fixture.componentRef.setInput('spell',structuredClone(entry));
    fixture.componentRef.setInput('sources',[structuredClone(entry)]);
    fixture.componentRef.setInput('resources',[{id:'sorcery-points',currentValue:9}]); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.metamagic-option').getAttribute('aria-pressed')).toBe('true');
    const loading = structuredClone(entry); delete loading.castingAvailability!.methods[0].metamagics;
    fixture.componentRef.setInput('sources',[loading]); fixture.detectChanges();
    expect(c.selectedMetamagic()?.key).toBe('metamagic-twinned-spell');
    expect(fixture.nativeElement.textContent).toContain('Sélection conservée');
    c.confirm(); expect(done).not.toHaveBeenCalled();
    fixture.componentRef.setInput('sources',[]); fixture.detectChanges();
    expect(c.selectedMetamagic()?.key).toBe('metamagic-twinned-spell');
    fixture.componentRef.setInput('sources',[structuredClone(entry)]); fixture.detectChanges();
    c.confirm(); expect(done).toHaveBeenLastCalledWith({sourceKey:entry.key,method:'standard-slot',castingLevel:1,metamagic:'metamagic-twinned-spell'});
    const refused = structuredClone(entry);
    refused.castingAvailability!.methods[0].metamagics![0].status='unavailable';
    fixture.componentRef.setInput('sources',[refused]); fixture.detectChanges();
    expect(c.selectedMetamagic()).toBeUndefined();
    fixture.componentRef.setInput('sources',[entry]); fixture.detectChanges();
    expect(c.selectedMetamagic()).toBeUndefined();
    c.selectMetamagic('metamagic-twinned-spell'); c.close(); expect(c.selectedMetamagic()).toBeUndefined();
    c.selectMetamagic('metamagic-twinned-spell');
    fixture.componentRef.setInput('spell',{...entry,spellId:2}); fixture.detectChanges();
    expect(c.selectedMetamagic()).toBeUndefined();
  });
  it('disables Twinned Spell using the server targeting reason without inferring targets locally', () => {
    const entry = spell();
    entry.castingAvailability!.methods[0].metamagics = [{key:'metamagic-twinned-spell', name:'Sort jumelé', cost:6,
      poolSlug:'sorcery-points', status:'unavailable', reason:'metamagic_multiple_possible_targets', playerChecks:[]}];
    const {fixture,c} = setup([entry]);
    expect(fixture.nativeElement.querySelector('.metamagic-option').disabled).toBe(true);
    expect(fixture.nativeElement.textContent).toContain('Ce sort peut cibler plusieurs créatures à ce niveau.');
    c.selectMetamagic('metamagic-twinned-spell'); expect(c.selectedMetamagic()).toBeUndefined();
  });
  it('hides metamagic without acquired options and never preselects one', () => {
    const { fixture, c } = setup();
    expect(fixture.nativeElement.querySelector('.metamagic')).toBeNull();
    const entry = spell();
    entry.castingAvailability!.methods[0].metamagics = [
      { key:'metamagic-subtle-spell', name:'Sort subtil', cost:7, poolSlug:'sorcery-points', status:'available', reason:null, playerChecks:[] },
      { key:'metamagic-twinned-spell', name:'Sort jumelé', cost:3, poolSlug:'sorcery-points', status:'unavailable', reason:'metamagic_self_range', playerChecks:[] },
    ];
    fixture.componentRef.setInput('sources', [entry]); fixture.detectChanges();
    expect(c.selectedMetamagic()).toBeUndefined();
    const buttons = fixture.nativeElement.querySelectorAll('.metamagic-option');
    expect(buttons[0].textContent).toContain('7 PS'); // Deliberately not the rules cost: server authority.
    expect(buttons[1].disabled).toBe(true);
    expect(buttons[1].textContent).toContain('portée personnelle');
    c.selectMetamagic('metamagic-twinned-spell'); expect(c.selectedMetamagic()).toBeUndefined();
    buttons[0].click(); fixture.detectChanges();
    expect(c.selectedMetamagic()?.cost).toBe(7);
    expect(fixture.nativeElement.textContent).toContain('+7 points de sorcellerie');
    const done = vi.fn(); c.confirmed.subscribe(done); c.confirm();
    expect(done).toHaveBeenLastCalledWith(expect.objectContaining({metamagic:'metamagic-subtle-spell'}));
    buttons[0].click(); fixture.detectChanges(); c.confirm();
    expect(done).toHaveBeenLastCalledWith({sourceKey:'acquisition:1', method:'standard-slot', castingLevel:1});
  });
  it('selects only one option, clears it on level changes, preserves refreshes, and locks pending casts', () => {
    const options = ['subtle','twinned'].map(name => ({key:`metamagic-${name}-spell`, name, cost:2, poolSlug:'sorcery-points', status:'available' as const, reason:null, playerChecks:[]}));
    const entry = spell('first', [ {...method('standard-slot',1), metamagics:options}, {...method('pact-slot',2), metamagics:options} ]);
    const {fixture,c} = setup([entry]);
    expect(c.selectedMetamagic()).toBeUndefined();
    expect(fixture.nativeElement.textContent).toContain('Choisissez d’abord');
    c.select(c.options()[0].key); c.selectMetamagic(options[0].key); c.selectMetamagic(options[1].key);
    expect(c.selectedMetamagic()?.key).toBe(options[0].key);
    c.select(c.options()[1].key); expect(c.selectedMetamagic()).toBeUndefined();
    c.selectMetamagic(options[0].key);
    fixture.componentRef.setInput('saving',true); fixture.detectChanges();
    c.selectMetamagic(options[1].key); expect(c.selectedMetamagic()?.key).toBe(options[0].key);
    fixture.componentRef.setInput('saving',false);
    fixture.componentRef.setInput('sources',[structuredClone(entry)]); fixture.detectChanges();
    expect(c.selectedMetamagic()?.key).toBe(options[0].key);
    const other = {...structuredClone(entry), key:'other', castingAvailability:{...entry.castingAvailability!, sourceKey:'other'}};
    fixture.componentRef.setInput('sources',[entry,other]); fixture.detectChanges();
    c.selectSource('other'); expect(c.selectedMetamagic()?.key).toBe(options[0].key);
  });
  it.each([
    { key: 'feature:13', spellId: 219, name: 'Foulée brumeuse', level: 2, pool: 'fey-touched-grant-13' },
    { key: 'feature:14', spellId: 430, name: 'Soins', level: 1, pool: 'fey-touched-grant-14' },
  ])('offers both Fey Touched modes for $name without sharing the free counter', ({ key, spellId, name, level, pool }) => {
    const methods: SpellCastingAvailability['methods'] = [
      { kind: 'resource', castingLevel: level, poolSlug: pool, cost: 1, status: 'available', reason: null },
      method('standard-slot', level),
    ];
    const entry = { ...spell(key, methods), spellId, name, level, source: 'Faveur des Fées', sourceType: 'feature' as const, castingAbility: 'wisdom' };
    const { fixture, c } = setup([entry]);
    fixture.componentRef.setInput('resources', [{ id: pool, currentValue: 1 }, { id: `spell-slot-${level}`, currentValue: 2 }]); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('[data-method=resource]').disabled).toBe(false);
    expect(fixture.nativeElement.querySelector('.level-option').disabled).toBe(false);
    expect(c.selected()).toBeUndefined();
    expect(c.otherOptions()[0].method.poolSlug).toBe(pool);
    expect(c.remaining(c.otherOptions()[0])).toBe(1);
    expect(c.remaining(c.standardOptions()[0])).toBe(2);
    expect(fixture.nativeElement.querySelector('.cast-confirm').disabled).toBe(true);
  });
  it('requires an explicit resource or slot choice and emits only on confirmation', () => {
    const resource: SpellCastingAvailability['methods'][number] = { kind: 'resource', castingLevel: 2, poolSlug: 'feat-use', cost: 2, status: 'available', reason: null };
    const entry = { ...spell('feature:1', [resource, method('standard-slot', 2)]), sourceType: 'feature' as const };
    const { fixture, c } = setup([entry]); const done = vi.fn(); c.confirmed.subscribe(done);
    const counters = [{ id: 'feat-use', currentValue: 3 }];
    fixture.componentRef.setInput('resources', counters); fixture.detectChanges();
    expect(c.selected()).toBeUndefined(); expect(done).not.toHaveBeenCalled();
    expect(fixture.nativeElement.textContent).toContain('2 unité(s) de ressource de capacité');
    expect(fixture.nativeElement.textContent).toContain('3 rest.');
    fixture.nativeElement.querySelector('[data-method=resource]').click(); fixture.detectChanges();
    expect(done).not.toHaveBeenCalled(); expect(counters[0].currentValue).toBe(3);
    expect(fixture.nativeElement.querySelector('.cast-cost').textContent).toContain('sans emplacement');
    fixture.nativeElement.querySelector('.cast-confirm').click();
    expect(done).toHaveBeenLastCalledWith({ sourceKey: 'feature:1', method: 'resource', castingLevel: 2 });
    c.select(c.standardOptions()[0].key); c.confirm();
    expect(done).toHaveBeenLastCalledWith({ sourceKey: 'feature:1', method: 'standard-slot', castingLevel: 2 });
  });
  it.each(['exhausted', 'insufficient_resource'])('shows a disabled feature resource reason: %s', reason => {
    const resource: SpellCastingAvailability['methods'][number] = { kind: 'resource', castingLevel: 1, poolSlug: 'feat-use', cost: 2, status: 'unavailable', reason };
    const { fixture, c } = setup([{ ...spell('feature:1', [resource]), sourceType: 'feature' }]);
    expect(c.standardOptions()).toEqual([]); expect(c.options()).toEqual([]);
    expect(fixture.nativeElement.querySelector('[data-method=resource]').disabled).toBe(true);
    expect(fixture.nativeElement.textContent).toContain(reason === 'exhausted' ? 'Aucune utilisation restante' : 'Ressource insuffisante');
    expect(fixture.nativeElement.querySelector('.cast-confirm').disabled).toBe(true);
  });
  it.each([
    ['normal', 'spell_not_prepared', 'Ce sort n’est pas préparé.'],
    ['normal', 'scroll_class_not_allowed', 'Ce parchemin est incompréhensible'],
    ['standard-slot', 'exhausted', 'Aucun emplacement de sort restant'],
  ] as const)('explains unavailable %s methods', (kind, reason, message) => {
    const entry = spell('source', [{ ...method('standard-slot', 1), kind, status: 'unavailable', reason }]);
    const { fixture, c } = setup([entry]);
    expect(fixture.nativeElement.textContent).toContain(message);
    expect(c.canConfirm()).toBe(false);
  });
  it('hides structurally absent slots and inapplicable ritual/pact methods, keeping exhausted slots', () => {
    const methods = Array.from({length:9}, (_, index) => method('standard-slot', index + 1));
    methods[1].status = 'unavailable'; methods[1].reason = 'exhausted';
    for (const option of methods.slice(2)) { option.status = 'unavailable'; option.reason = 'inactive_pool'; }
    methods.push({...method('ritual',1),status:'unavailable',reason:'not_a_ritual'},
      {...method('pact-slot',2),status:'unavailable',reason:'inactive_pool'});
    const { fixture, c } = setup([spell('wizard', methods)]);
    // Even a historical or malformed local counter cannot revive an inactive server pool.
    fixture.componentRef.setInput('resources',[{id:'spell-slot-3',currentValue:1}]); fixture.detectChanges();
    const buttons = fixture.nativeElement.querySelectorAll('.level-option') as NodeListOf<HTMLButtonElement>;
    expect(Array.from(buttons, button => button.querySelector('strong')!.textContent!.trim())).toEqual(['I','II']);
    expect(buttons[0].disabled).toBe(false); expect(buttons[1].disabled).toBe(true);
    expect(fixture.nativeElement.querySelector('.method-option')).toBeNull();
    expect(c.options()).toHaveLength(1);
  });
  it.each(['missing_counter','invalid_counter','duplicate_counter','pool_context_missing'])('keeps compatible unknown pools for %s', reason => {
    const entry = spell('wizard', [{...method('standard-slot',2),status:'unknown',reason},
      {...method('pact-slot',2),status:'unknown',reason}]);
    const { fixture, c } = setup([entry]);
    expect(c.displayOptions()).toHaveLength(2); expect(c.options()).toHaveLength(0);
    const buttons = fixture.nativeElement.querySelectorAll('.cast-option') as NodeListOf<HTMLButtonElement>;
    expect(buttons).toHaveLength(2);
    for (const button of buttons) { expect(button.disabled).toBe(true); expect(button.getAttribute('aria-label')).toContain('Disponibilité inconnue.'); }
  });
  it('retains exhausted pact and ambiguous ritual prerequisites without inventing eligibility', () => {
    const { c } = setup([spell('wizard', [{...method('pact-slot',2),status:'unavailable',reason:'exhausted'},
      {...method('ritual',1),status:'unavailable',reason:'ritual_feature_or_preparation_missing'}])]);
    expect(c.otherOptions()).toHaveLength(2); expect(c.options()).toHaveLength(0);
  });
  it('renders compact Roman levels with informative disabled states and no lower-level slots', () => {
    const methods = [method('standard-slot', 1), method('standard-slot', 3), method('standard-slot', 4), method('standard-slot', 5)];
    methods[2].status = 'unavailable'; methods[2].reason = 'exhausted'; methods[3].status = 'unknown';
    const entry = spell('wizard', methods); entry.level = 3;
    const { fixture, c } = setup([entry]);
    fixture.componentRef.setInput('resources', [{id:'spell-slot-3',currentValue:2},{id:'spell-slot-4',currentValue:0}]); fixture.detectChanges();
    const buttons = fixture.nativeElement.querySelectorAll('.level-option') as NodeListOf<HTMLButtonElement>;
    expect(Array.from(buttons, b => b.querySelector('strong')!.textContent!.trim())).toEqual(['III','IV','V']);
    expect(buttons[0].querySelector('small')!.textContent).toContain('2 rest.');
    expect(buttons[1].disabled).toBe(true); expect(buttons[1].getAttribute('aria-label')).toContain('Aucun emplacement de sort restant pour cette méthode.');
    expect(buttons[2].disabled).toBe(true); expect(buttons[2].getAttribute('aria-label')).toContain('Disponibilité inconnue.');
    expect(buttons[0].getAttribute('aria-label')).toContain('wizard · Emplacement standard · niveau 3');
    expect(buttons[0].getAttribute('aria-label')).toContain('coût : 1 emplacement(s)');
    buttons[0].focus(); expect(document.activeElement).toBe(buttons[0]);
    expect(getComputedStyle(buttons[0]).minHeight).toBe('44px');
    expect(getComputedStyle(fixture.nativeElement.querySelector('.levels')).flexWrap).toBe('wrap');
    const selected = c.selected(); c.select(c.displayOptions()[1].key); expect(c.selected()).toBe(selected);
    expect(buttons[1].title).toBe(buttons[1].getAttribute('aria-label'));
    expect(buttons[2].title).toBe(buttons[2].getAttribute('aria-label'));
  });
  it('preserves separate options when the same level has distinct costs or pools', () => {
    const a = method('standard-slot', 2); const b = {...a,cost:2}; const pact = method('pact-slot',2);
    const { c } = setup([spell('wizard',[a,b,pact])]);
    expect(c.options()).toHaveLength(3); expect(new Set(c.options().map(option=>option.key)).size).toBe(3);
    expect(c.selected()).toBeUndefined();
    c.select(c.options()[1].key); expect(c.selected()?.method.cost).toBe(2);
  });
  it('shows unknown quantities for missing, duplicated or invalid counters without inferring availability', () => {
    const { fixture, c } = setup(); const option = c.options()[0];
    expect(c.remaining(option)).toBeNull();
    for (const resources of [[{id:'spell-slot-1',currentValue:-1}], [{id:'spell-slot-1',currentValue:1.5}],
      [{id:'spell-slot-1',currentValue:2},{id:'spell-slot-1',currentValue:2}]]) {
      fixture.componentRef.setInput('resources', resources); fixture.detectChanges(); expect(c.remaining(option)).toBeNull();
      expect(fixture.nativeElement.querySelector('.level-option').disabled).toBe(false);
    }
    fixture.componentRef.setInput('resources', [{id:'spell-slot-1',currentValue:0}]); fixture.detectChanges();
    expect(c.remaining(option)).toBe(0); expect(c.options()).toHaveLength(1);
  });
  it('opens a native modal, shows facts and preselects its only executable combination', () => {
    const { fixture, c } = setup(); const done = vi.fn(); c.confirmed.subscribe(done);
    expect(fixture.nativeElement.querySelector('dialog').open).toBe(true);
    expect(fixture.nativeElement.textContent).toContain('Abjuration');
    expect(fixture.nativeElement.textContent).toContain('1 action');
    expect(fixture.nativeElement.querySelector('.cast-option').getAttribute('aria-pressed')).toBe('true');
    expect(fixture.nativeElement.querySelector('.source-picker')).toBeNull();
    fixture.nativeElement.querySelector('.cast-confirm').click();
    expect(done).toHaveBeenCalledWith({ sourceKey: 'acquisition:1', method: 'standard-slot', castingLevel: 1 });
  });
  it('requires an explicit choice between levels, methods and exact multiclass sources', () => {
    const sources = [spell('wizard', [method('standard-slot', 1), method('standard-slot', 3), method('ritual', 1)]),
      { ...spell('bard', [method('pact-slot', 3)]), policyId: 2 }];
    const { fixture, c } = setup(sources); const done = vi.fn(); c.confirmed.subscribe(done);
    expect(c.selected()).toBeUndefined(); expect(fixture.nativeElement.querySelector('.cast-confirm').disabled).toBe(true);
    const source = fixture.nativeElement.querySelector('.source-picker select') as HTMLSelectElement;
    source.value = 'wizard'; source.dispatchEvent(new Event('change')); fixture.detectChanges();
    fixture.nativeElement.querySelectorAll('.level-option')[1].click(); fixture.detectChanges(); c.confirm();
    expect(done).toHaveBeenLastCalledWith({ sourceKey: 'wizard', method: 'standard-slot', castingLevel: 3 });
    source.value = 'bard'; source.dispatchEvent(new Event('change')); fixture.detectChanges(); c.confirm();
    expect(done).toHaveBeenLastCalledWith({ sourceKey: 'bard', method: 'pact-slot', castingLevel: 3 });
    expect(c.selected()?.source.policyId).toBe(2);
  });
  it('keeps a class option when the feat grant is unavailable, ignoring the global status', () => {
    const feat = spell('feature:1'); feat.sourceType = 'feature'; feat.castingAvailability!.methods[0].status = 'unknown';
    const learned = spell(); learned.castingAvailability!.status = 'unknown';
    const { c } = setup([feat, learned]);
    expect(c.options()).toHaveLength(1); expect(c.selected()?.source.key).toBe(learned.key);
    expect(c.activeSource()?.key).toBe(learned.key);
  });
  it('does not offer unknown, exhausted, unresolved or mismatched methods or unrelated spells', () => {
    const sources = [spell('unknown'), spell('empty'), spell('unresolved'), spell('wrong'), { ...spell('other'), spellId: 2 }];
    sources[0].castingAvailability!.methods[0].status = 'unknown';
    sources[1].castingAvailability!.methods[0].status = 'unavailable';
    sources[2].castingAvailability!.methods[0].kind = 'normal';
    sources[3].castingAvailability!.sourceKey = 'mismatch';
    const { fixture, c } = setup(sources); const done = vi.fn(); c.confirmed.subscribe(done); c.confirm();
    expect(c.options()).toEqual([]); expect(done).not.toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('.cast-confirm').disabled).toBe(true);
    expect(fixture.nativeElement.textContent).toContain('Disponibilité inconnue');
  });
  it.each(['ritual', 'cantrip'] as const)('offers %s with its server level and no slot', kind => {
    const entry = spell('free', [method(kind, kind === 'cantrip' ? 0 : 1)]);
    entry.level = kind === 'cantrip' ? 0 : 1;
    const { fixture, c } = setup([entry]);
    expect(c.selected()?.method.castingLevel).toBe(entry.level);
    expect(fixture.nativeElement.textContent).toContain('Aucun emplacement consommé.');
    expect(fixture.nativeElement.querySelector('.higher-levels')).toBeNull();
  });
  it('shows higher-level effects before selecting a slot', () => {
    const entry = spell('higher', [method('standard-slot', 1), method('standard-slot', 3)]);
    entry.details!.higherLevels = 'Un dé supplémentaire.';
    const { fixture } = setup([entry]);
    expect(fixture.nativeElement.querySelector('.higher-level-description').textContent).toContain('Un dé supplémentaire.');
    fixture.nativeElement.querySelectorAll('.level-option')[1].click(); fixture.detectChanges();
    expect(fixture.nativeElement.querySelectorAll('.higher-levels')).toHaveLength(1);
  });
  it.each([null, '', 'Aucun effet supplémentaire à un niveau supérieur'])('shows missing or absent higher-level effects only on upcasting: %s', text => {
    const entry = spell('higher', [method('standard-slot', 1), method('standard-slot', 3)]);
    entry.details!.higherLevels = text;
    const { fixture } = setup([entry]);
    expect(fixture.nativeElement.querySelector('.higher-level-description')).toBeNull();
    fixture.nativeElement.querySelectorAll('.level-option')[1].click(); fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain(text || 'Effet à plus haut niveau non renseigné');
  });
  it('cancels without emitting a selection and handles Escape', () => {
    const { fixture, c } = setup(); const done = vi.fn(); const closed = vi.fn();
    c.confirmed.subscribe(done); c.closed.subscribe(closed);
    fixture.nativeElement.querySelector('.cancel').click();
    const event = new Event('cancel', { cancelable: true }); fixture.nativeElement.querySelector('dialog').dispatchEvent(event);
    expect(event.defaultPrevented).toBe(true); expect(closed).toHaveBeenCalledTimes(2); expect(done).not.toHaveBeenCalled();
  });
  it('prevents new selections while unresolved and emits retry without creating a command', () => {
    const { fixture, c } = setup(); const retry = vi.fn(); const done = vi.fn(); c.retried.subscribe(retry); c.confirmed.subscribe(done);
    const pending = { name: 'Historique', source: 'Magicien', command: { revision: 42, requestId: 'unchanged', sourceKey: 'acquisition:1', method: 'standard-slot' as const, castingLevel: 1 } };
    fixture.componentRef.setInput('pending', pending); fixture.componentRef.setInput('uncertain', true);
    fixture.componentRef.setInput('error', 'Résultat incertain'); fixture.detectChanges();
    c.confirm(); expect(done).not.toHaveBeenCalled(); expect(fixture.nativeElement.querySelector('.cast-option')).toBeNull();
    fixture.nativeElement.querySelector('.retry').click(); expect(retry).toHaveBeenCalledTimes(1); expect(c.pending()).toBe(pending);
    fixture.componentRef.setInput('saving', true); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.retry').disabled).toBe(true);
    const closed = vi.fn(); c.closed.subscribe(closed); c.close(); expect(closed).not.toHaveBeenCalled();
  });
  it('invalidates a selected combination when fresh server methods remove it', () => {
    const entry = spell('choice', [method('standard-slot', 1), method('pact-slot', 2)]);
    const { fixture, c } = setup([entry]); c.select(c.options()[0].key);
    fixture.componentRef.setInput('sources', [spell('choice', [method('pact-slot', 2)])]); fixture.detectChanges();
    expect(c.selected()).toBeUndefined(); expect(fixture.nativeElement.querySelector('.cast-confirm').disabled).toBe(true);
  });
});
