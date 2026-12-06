import { Component, input, inject } from '@angular/core';
import { FormsModule, ControlContainer } from '@angular/forms';
import type { FeatureDefinitionManager } from '../../feature-definition-manager';

type EditorContext = Pick<FeatureDefinitionManager, 'abilityLabels' | 'addSpellGrant' | 'choiceAllowed' | 'configureCasting' | 'editSpellGrant' | 'editingGrantId' | 'enableSpellGrant' | 'freeCasting' | 'freeLevel' | 'freeMaximumType' | 'freeMinimumMaximum' | 'freeRecharge' | 'freeScalingAbility' | 'freeUses' | 'grantCastingAbility' | 'grantClassId' | 'grantClasses' | 'grantMode' | 'grantExplicit' | 'grantAllowedSpellIds' | 'grantSchools' | 'isCantripGrant' | 'grantSpellId' | 'grantSpellLevel' | 'grantSpells' | 'grantUnlockLevel' | 'progressionCasting' | 'progressionCost' | 'progressionCostMode' | 'progressionInputLabel' | 'progressionLevel' | 'progressionOverdraft' | 'readOnly' | 'removeSpellGrant' | 'selectedFeatureId' | 'spellGrantEditing' | 'spellGrantError' | 'spellGrantLoading' | 'spellGrants' | 'standardCasting' | 'startSpellGrant'>;

@Component({
  selector: 'app-feature-spells',
  standalone: true,
  imports: [FormsModule],
  viewProviders: [{ provide: ControlContainer, useFactory: () => inject(ControlContainer, { skipSelf: true }) }],
  templateUrl: './feature-spells.html',
  styleUrl: './feature-spells.scss',
})
export class FeatureSpells {
  readonly editor = input.required<EditorContext>();
  protected get abilityLabels() { return this.editor().abilityLabels; }
  protected get addSpellGrant() { return this.editor().addSpellGrant.bind(this.editor()); }
  protected get choiceAllowed() { return this.editor().choiceAllowed; }
  protected get configureCasting() { return this.editor().configureCasting; }
  protected set configureCasting(value: EditorContext['configureCasting']) { this.editor().configureCasting = value; }
  protected get editSpellGrant() { return this.editor().editSpellGrant.bind(this.editor()); }
  protected get editingGrantId() { return this.editor().editingGrantId; }
  protected set editingGrantId(value: EditorContext['editingGrantId']) { this.editor().editingGrantId = value; }
  protected get enableSpellGrant() { return this.editor().enableSpellGrant.bind(this.editor()); }
  protected get freeCasting() { return this.editor().freeCasting; }
  protected set freeCasting(value: EditorContext['freeCasting']) { this.editor().freeCasting = value; }
  protected get freeLevel() { return this.editor().freeLevel; }
  protected set freeLevel(value: EditorContext['freeLevel']) { this.editor().freeLevel = value; }
  protected get freeMaximumType() { return this.editor().freeMaximumType; }
  protected set freeMaximumType(value: EditorContext['freeMaximumType']) { this.editor().freeMaximumType = value; }
  protected get freeMinimumMaximum() { return this.editor().freeMinimumMaximum; }
  protected set freeMinimumMaximum(value: EditorContext['freeMinimumMaximum']) { this.editor().freeMinimumMaximum = value; }
  protected get freeRecharge() { return this.editor().freeRecharge; }
  protected set freeRecharge(value: EditorContext['freeRecharge']) { this.editor().freeRecharge = value; }
  protected get freeScalingAbility() { return this.editor().freeScalingAbility; }
  protected set freeScalingAbility(value: EditorContext['freeScalingAbility']) { this.editor().freeScalingAbility = value; }
  protected get freeUses() { return this.editor().freeUses; }
  protected set freeUses(value: EditorContext['freeUses']) { this.editor().freeUses = value; }
  protected get grantCastingAbility() { return this.editor().grantCastingAbility; }
  protected set grantCastingAbility(value: EditorContext['grantCastingAbility']) { this.editor().grantCastingAbility = value; }
  protected get grantClassId() { return this.editor().grantClassId; }
  protected set grantClassId(value: EditorContext['grantClassId']) { this.editor().grantClassId = value; }
  protected get grantClasses() { return this.editor().grantClasses; }
  protected get grantMode() { return this.editor().grantMode; }
  protected set grantMode(value: EditorContext['grantMode']) { this.editor().grantMode = value; }
  protected get grantExplicit() { return this.editor().grantExplicit; }
  protected set grantExplicit(value: boolean) { this.editor().grantExplicit = value; }
  protected get grantAllowedSpellIds() { return this.editor().grantAllowedSpellIds; }
  protected spellSearch = '';
  protected get matchingSpells() { return this.grantSpells().filter(spell => spell.level === Number(this.grantSpellLevel) && spell.name.toLocaleLowerCase().includes(this.spellSearch.toLocaleLowerCase())); }
  protected toggleAllowedSpell(id: number, checked: boolean): void {
    this.editor().grantAllowedSpellIds = checked ? [...new Set([...this.grantAllowedSpellIds, id])] : this.grantAllowedSpellIds.filter(value => value !== id);
  }
  protected spellName(id: number): string { return this.grantSpells().find(spell => spell.id === id)?.name ?? `Sort #${id}`; }
  protected get grantSchools() { return this.editor().grantSchools; }
  protected get isCantripGrant() { return this.editor().isCantripGrant; }
  protected set grantSchools(value: EditorContext['grantSchools']) { this.editor().grantSchools = value; }
  protected get grantSpellId() { return this.editor().grantSpellId; }
  protected set grantSpellId(value: EditorContext['grantSpellId']) { this.editor().grantSpellId = value; }
  protected get grantSpellLevel() { return this.editor().grantSpellLevel; }
  protected set grantSpellLevel(value: EditorContext['grantSpellLevel']) { this.editor().grantSpellLevel = value; }
  protected get grantSpells() { return this.editor().grantSpells; }
  protected get grantUnlockLevel() { return this.editor().grantUnlockLevel; }
  protected set grantUnlockLevel(value: EditorContext['grantUnlockLevel']) { this.editor().grantUnlockLevel = value; }
  protected get progressionCasting() { return this.editor().progressionCasting; }
  protected set progressionCasting(value: EditorContext['progressionCasting']) { this.editor().progressionCasting = value; }
  protected get progressionCost() { return this.editor().progressionCost; }
  protected set progressionCost(value: EditorContext['progressionCost']) { this.editor().progressionCost = value; }
  protected get progressionCostMode() { return this.editor().progressionCostMode; }
  protected set progressionCostMode(value: EditorContext['progressionCostMode']) { this.editor().progressionCostMode = value; }
  protected get progressionInputLabel() { return this.editor().progressionInputLabel; }
  protected set progressionInputLabel(value: EditorContext['progressionInputLabel']) { this.editor().progressionInputLabel = value; }
  protected get progressionLevel() { return this.editor().progressionLevel; }
  protected set progressionLevel(value: EditorContext['progressionLevel']) { this.editor().progressionLevel = value; }
  protected get progressionOverdraft() { return this.editor().progressionOverdraft; }
  protected set progressionOverdraft(value: EditorContext['progressionOverdraft']) { this.editor().progressionOverdraft = value; }
  protected get readOnly() { return this.editor().readOnly; }
  protected get removeSpellGrant() { return this.editor().removeSpellGrant.bind(this.editor()); }
  protected get selectedFeatureId() { return this.editor().selectedFeatureId; }
  protected get spellGrantEditing() { return this.editor().spellGrantEditing; }
  protected get spellGrantError() { return this.editor().spellGrantError; }
  protected get spellGrantLoading() { return this.editor().spellGrantLoading; }
  protected get spellGrants() { return this.editor().spellGrants; }
  protected get standardCasting() { return this.editor().standardCasting; }
  protected set standardCasting(value: EditorContext['standardCasting']) { this.editor().standardCasting = value; }
  protected get startSpellGrant() { return this.editor().startSpellGrant.bind(this.editor()); }
}
