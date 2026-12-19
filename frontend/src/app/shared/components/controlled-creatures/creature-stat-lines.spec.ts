import {describe,expect,it} from 'vitest';
import {applyCreatureStatEdits,creatureStatEditorValues,creatureStatLines,creatureStatPresentation} from './creature-stat-lines';
import {DAMAGE_TYPES} from '../damage-affinities/damage-affinities';
import {getBeastBonus} from '../../../features/player-portal/components/character-statistics/skill-bonus';

describe('Creature stat metadata', () => {
  it('formats legacy and imported entries while ignoring absent fields', () => {
    const block = {proficiencies:[{proficiency:{index:'saving-throw-charisma'},value:-1},{proficiency:{index:'skill-perception'},value:5}],
      damage_resistances:['fire',{name:'cold',condition:'non magique'}],condition_immunities:['poisoned'],languages:'Abyssal, télépathie 36 m'};
    expect(creatureStatLines(block)).toEqual([
      {label:'Jets de sauvegarde',text:'CHA -1'}, {label:'Maîtrises / compétences',text:'Perception +5'},
      {label:'Résistances aux dégâts',text:'Feu · Froid (non magique)'}, {label:'Immunités aux états',text:'Empoisonné'},
      {label:'Langues',text:'Abyssal, télépathie 36 m'},
    ]);
    expect(creatureStatLines({})).toEqual([]);
  });

  it('uses shared cards for recognized English or French damage types and retains conditional rules', () => {
    const result = creatureStatPresentation({
      damageResistances:['Froid, Feu, Foudre','cold',{name:'piercing',condition:'attaques non magiques'}],
      damageImmunities:['poison'],damageVulnerabilities:['radiant'],
      damage_resistances:['bludgeoning, slashing and piercing from nonmagical attacks'],
      conditionImmunities:['poisoned'],languages:['abyssal'],
    },DAMAGE_TYPES);
    expect(result.affinities).toEqual([
      {type:'cold',kind:'resistance'},{type:'fire',kind:'resistance'},{type:'lightning',kind:'resistance'},
      {type:'poison',kind:'immunity'},{type:'radiant',kind:'vulnerability'},
    ]);
    expect(result.lines).toEqual([
      {label:'Résistances aux dégâts',text:'Perforant (attaques non magiques) · bludgeoning, slashing and piercing from nonmagical attacks'},
      {label:'Immunités aux états',text:'Empoisonné'}, {label:'Langues',text:'Abyssal'},
    ]);
  });

  it('does not rewrite imported data on an unrelated bestiary edit', () => {
    const block = {proficiencies:[{proficiency:{index:'skill-perception'},value:4}],damage_resistances:['cold'],metadata:{source:'import'}};
    const original = structuredClone(block);
    const before = creatureStatEditorValues(block);
    applyCreatureStatEdits(block,before,{...before});
    expect(block).toEqual(original);
  });

  it('stores manual bonuses in the format already consumed by Wild Shape', () => {
    const block: Record<string,unknown> = {damage_resistances:['cold']};
    const before = creatureStatEditorValues(block);
    applyCreatureStatEdits(block,before,{...before,skills:'Perception +5 ; Discrétion +4',saves:'DEX +5 ; CHA -1',damageResistances:'Feu'});
    expect(creatureStatEditorValues(block)).toMatchObject({skills:'Perception +5 · Discrétion +4',saves:'DEX +5 · CHA -1',damageResistances:'Feu'});
    expect(block['damage_resistances']).toBeNull();
    expect(getBeastBonus(block['proficiencies'],{slug:'saving-throw-dexterity',name:'Dextérité',ability:'dexterity'},'SAVING_THROW')).toBe(5);
    expect(getBeastBonus(block['proficiencies'],{slug:'perception',name:'Perception',ability:'wisdom'},'SKILL')).toBe(5);
  });
});
