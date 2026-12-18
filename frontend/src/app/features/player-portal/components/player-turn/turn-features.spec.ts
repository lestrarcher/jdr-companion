import { describe, expect, it } from 'vitest';
import type { CharacterFeatSummary, CharacterFeatureSummary } from '@core/services/character-api.service';
import type { CommonActionGrant } from '@core/models/common-action-grant.model';
import { grantedTurnSections, groupTurnFeatures } from './turn-features';

function feature(id: number, activationType: string, visible = true): CharacterFeatureSummary {
  return { id, slug: `feature-${id}`, name: `Feature ${id}`, description: null, activationType, visible, custom: false, sourceType: 'progression', sourceId: 1, sourceName: 'Test', unlockLevel: 1, displayOrder: 0, resource: null };
}
function grant(action: CommonActionGrant['action'], cost = 0, section: CommonActionGrant['section'] = 'bonus'): CommonActionGrant {
  return { action, cost, section, condition: '', effect: '' };
}
const ruse = { ...feature(10, 'bonus_action'), slug: 'unrelated-homebrew', custom: true, name: 'Ruse',
  commonActionGrants: { hideParent: true, grants: [grant('dash'), grant('disengage'), grant('hide')] } };
const bonus = (features: CharacterFeatureSummary[], feats: CharacterFeatSummary[] = []) => grantedTurnSections(features, feats).find(s => s.id === 'bonus')!.rules;

describe('groupTurnFeatures', () => {
  it('does not duplicate the dedicated lunar healing action', () => {
    expect(groupTurnFeatures([{ ...feature(1, 'bonus_action'), slug: 'circle-of-the-moon-lunar-healing' }])['bonus']).toEqual([]);
  });
  it('expands configured capabilities, including homebrew, without slug-based rules', () => {
    expect(groupTurnFeatures([ruse])['bonus']).toEqual([]);
    const options = bonus([ruse, ruse]).filter(rule => rule.grantedOnly);
    expect(options.map(rule => rule.id)).toEqual(['dash', 'disengage', 'hide']);
    expect(options.every(rule => rule.grants?.length === 1 && rule.grants[0].name === 'Ruse')).toBe(true);
    expect(bonus([{ ...ruse, visible: false }]).some(r => r.grants)).toBe(false);
    const unconfigured = { ...ruse, slug: 'cunning-action', commonActionGrants: null };
    expect(groupTurnFeatures([unconfigured])['bonus']).toHaveLength(1);
    expect(bonus([unconfigured]).some(r => r.grants)).toBe(false);
    expect(groupTurnFeatures([{ ...ruse, commonActionGrants: { ...ruse.commonActionGrants, hideParent: false } }])['bonus']).toHaveLength(1);
  });
  it('deduplicates across sources and preserves each distinct cost and effect', () => {
    const monk = { ...feature(11, 'bonus_action'), resource: {id: 5, slug: 'ki-points', name: 'Ki'},
      commonActionGrants: { hideParent: true, grants: [{ ...grant('dash', 1), effect: 'Saut doublé' }] } };
    const dash = bonus([ruse, monk]).filter(r => r.id === 'dash');
    expect(dash).toHaveLength(1);
    expect(dash[0].grants?.map(o => [o.name, o.cost, o.resource?.slug, o.effect])).toEqual([
      ['Ruse', 0, undefined, ''], ['Feature 11', 1, 'ki-points', 'Saut doublé'],
    ]);
    const feat: CharacterFeatSummary = { id: 1, featId: 7, slug: 'homebrew', name: 'Don', description: null, chosenAbility: null, abilityIncrease: 0, acquiredAtLevel: 4,
      commonActionGrants: { hideParent: false, grants: [grant('dash'), {...grant('shove'), effect: 'Bousculer avec le bouclier'}] } };
    expect(bonus([ruse], [feat]).find(r => r.id === 'dash')?.grants).toHaveLength(2);
    const shove = bonus([], [feat]).filter(r => r.id === 'shove');
    expect(shove).toHaveLength(1);
    expect(shove[0].name).toBe('Bousculade');
    expect(shove[0].grants?.[0].name).toBe('Don');
  });
  it('merges with ordinary actions without duplicating them and supports new sections', () => {
    const configured = { ...feature(2, 'passive'), commonActionGrants: { hideParent: true, grants: [grant('dash', 0, 'action'), grant('hide', 0, 'free')] } };
    const all = grantedTurnSections([configured]);
    expect(all.find(s => s.id === 'action')!.rules.filter(r => r.id === 'dash')).toHaveLength(1);
    expect(all.find(s => s.id === 'free')!.rules[0].id).toBe('hide');
  });
  it('groups all supported active types and excludes passive, unknown and hidden features', () => {
    const result = groupTurnFeatures([feature(1,'action'), feature(2,'bonus_action'), feature(3,'reaction'), feature(4,'free_action'), feature(5,'special'), feature(6,'passive'), feature(7,'unknown'), feature(8,'action',false), feature(1,'action')]);
    expect(Object.values(result).map(group => group.map(f => f.id))).toEqual([[1],[2],[3],[4],[5]]);
  });
});
