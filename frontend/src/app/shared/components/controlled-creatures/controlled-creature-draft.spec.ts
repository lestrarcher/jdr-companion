import { describe, expect, it } from 'vitest';
import type { ControlledCreatureOption } from '../../../core/models/controlled-creature.model';
import { hitDiceBounds, newCreatureRequestId, newDraft, newEntry, prepareCreatureCreation } from './controlled-creature-draft';

const wolf: ControlledCreatureOption = {id: 7, slug:'loup',name:'Loup',creatureType:'beast',creatureSubtypes:[],
  challengeRating:'1/4',imageUrl:null,armorClass:13,hitPoints:11,hitDice:'2d8+2'};
const owl: ControlledCreatureOption = {...wolf,id:8,slug:'chouette',name:'Chouette',hitPoints:1,hitDice:'1d4-1'};
function draft() {
  const value = newDraft();
  value.name = 'Invocations'; value.sourceLabel = 'Attribution MJ';
  value.entries[0].referenceId = 7; value.entries[0].quantity = 8;
  return value;
}
describe('Controlled creature creation validation', () => {
  it('creates a mixed group with an independent sum of physical dice per individual', () => {
    const value = draft();
    value.entries[0].quantity = 2; value.entries[0].useRolled = true; value.entries[0].rolls = '6, 12';
    value.entries.push({...newEntry(),referenceId:8,name:'Familier',appearance:'Dragon féerique',personality:'Souvenir'});
    expect(prepareCreatureCreation(value,[wolf,owl])).toEqual({name:'Invocations',sourceLabel:'Attribution MJ',kind:'summon',
      entries:[{referenceId:7,quantity:2,control:'player',rolledHitPoints:[6,12]},
        {referenceId:8,quantity:1,control:'player',name:'Familier',appearance:'Dragon féerique',personality:'Souvenir'}]});
  });
  it('requires a valid and complete reference, total group size and integer quantity', () => {
    const value = draft();
    expect(typeof prepareCreatureCreation(value,[])).toBe('string');
    value.entries[0].quantity = 1.5;
    expect(typeof prepareCreatureCreation(value,[wolf])).toBe('string');
    value.entries[0].quantity = 64; value.entries.push({...newEntry(),referenceId:8});
    expect(typeof prepareCreatureCreation(value,[wolf,owl])).toBe('string');
  });
  it('rejects invalid dice counts, invalid bounds and invalid modifiers', () => {
    const value = draft(); value.entries[0].quantity = 2; value.entries[0].useRolled = true;
    for (const rolls of ['1, 16','2, 17','4','7.5, 6','6, -2','']) {
      value.entries[0].rolls = rolls; expect(typeof prepareCreatureCreation(value,[wolf])).toBe('string');
    }
    expect(hitDiceBounds('2d8+2')).toEqual({min:2,max:16,modifier:2});
    expect(hitDiceBounds('1d4-1')).toEqual({min:1,max:4,modifier:-1});
    expect(hitDiceBounds('2d0')).toBeNull();
    value.entries[0].rolls = '2,16';
    expect(typeof prepareCreatureCreation(value,[wolf])).toBe('object');
  });
  it('generates valid UUID v4 request IDs', () => {
    const id = newCreatureRequestId();
    expect(id).toMatch(/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/);
    expect(newCreatureRequestId()).not.toBe(id);
  });
});
