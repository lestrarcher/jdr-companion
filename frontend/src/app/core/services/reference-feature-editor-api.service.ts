export interface NaturalAttackDamage { dice: string; damageType: string; }
export interface FeatureAttackEffect {
  key: string; type: 'natural-attack' | 'unarmed-damage' | 'improvised-proficiency';
  name?: string; dice?: string; damageType?: string; ability?: string; proficient?: boolean;
  attackBonus?: number; damageBonus?: number; conditions?: string[]; notes?: string[]; unarmed?: boolean;
  profileKey?: string; rank?: number; additionalDamage?: NaturalAttackDamage[];
}
import { inject, Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { REFERENCE_EDITOR_SCOPE } from './reference-editor-context';
import type { FeatureListResponse, ResourceListResponse, FeatureRuleListResponse, ResourceRuleListResponse, SaveFeaturePayload, SaveResourcePayload, CreateFeatureRulePayload, UpdateFeatureRulePayload, CreateResourceRulePayload, UpdateResourceRulePayload, CharacterFeatureDefinition, TrackableResourceDefinition, CharacterFeatureRule, TrackableResourceRule } from './legacy-character-feature-api.service';

@Injectable()
export class ReferenceFeatureEditorApiService {
  private readonly http=inject(HttpClient);
  readonly scope=inject(REFERENCE_EDITOR_SCOPE);
  private url(category: string) { return `/api/reference/${this.scope}/${category}/editor`; }
  getFeatureSpellGrantOptions(featureId: number) {
    return this.http.get<{ choiceAllowed: boolean; classes: { id: number; name: string }[]; spells: { id: number; name: string; level: number }[] }>(`/api/reference/${this.scope}/features/${featureId}/spell-grants/options`);
  }
  getFeatureSpellGrants(featureId: number) {
    return this.http.get<{ grants: FeatureSpellGrant[] }>(`/api/reference/${this.scope}/features/${featureId}/spell-grants`);
  }
  addFeatureSpellGrant(featureId: number, payload: FeatureSpellGrantPayload) {
    return this.http.post<{ grants: FeatureSpellGrant[] }>(`/api/reference/${this.scope}/features/${featureId}/spell-grants`, payload);
  }
  deleteFeatureSpellGrant(featureId: number, grantId: number) {
    return this.http.delete<{ grants: FeatureSpellGrant[] }>(`/api/reference/${this.scope}/features/${featureId}/spell-grants/${grantId}`);
  }
  configureFeatureSpellGrant(featureId: number, grantId: number, payload: Partial<FeatureSpellGrantPayload> & { enabled?: boolean }) {
    return this.http.patch<{ grants: FeatureSpellGrant[] }>(`/api/reference/${this.scope}/features/${featureId}/spell-grants/${grantId}`, payload);
  }
  getTemporaryEffect(id: number) { return this.http.get<FeatureTemporaryEffectResponse>(`${this.url('features')}/${id}/temporary-effect`); }
  saveTemporaryEffect(id: number, payload: { expectedVersion: number; enabled: boolean; definition: Record<string, unknown> }) { return this.http.put<FeatureTemporaryEffectResponse>(`${this.url('features')}/${id}/temporary-effect`, payload); }
  getFeatures() { return this.http.get<FeatureListResponse>(this.url('features')); }
  deletePersonalFeature(id: number) { return this.http.delete<void>(`/api/reference/custom/features/${id}`); }
  deletePersonalResource(id: number) { return this.http.delete<void>(`/api/reference/custom/resources/${id}`); }
  getResources() { return this.http.get<ResourceListResponse>(this.url('resources')); }
  createFeature(payload: SaveFeaturePayload & { attackEffects?: FeatureAttackEffect[] }) {
    const {custom: _origin,...data}=payload;
    return this.http.post<{feature: CharacterFeatureDefinition}>(this.url('features'),data);
  }
  updateFeature(id: number,payload: Partial<SaveFeaturePayload> & { attackEffects?: FeatureAttackEffect[] }) {
    const {custom: _origin,slug: _slug,...data}=payload;
    return this.http.patch<{feature: CharacterFeatureDefinition}>(`${this.url('features')}/${id}`,data);
  }
  createResource(payload: SaveResourcePayload) {
    const {custom: _origin,...data}=payload;
    return this.http.post<{resource: TrackableResourceDefinition}>(this.url('resources'),data);
  }
  updateResource(id: number,payload: Partial<SaveResourcePayload>) {
    const {custom: _origin,slug: _slug,...data}=payload;
    return this.http.patch<{resource: TrackableResourceDefinition}>(`${this.url('resources')}/${id}`,data);
  }
  getRules() { return this.http.get<FeatureRuleListResponse>(this.url('feature-rules')); }
  createRule(payload: CreateFeatureRulePayload) {
    // The old form carries a technical level for progression sources. Only the threshold is meaningful.
    const data=payload.sourceType==='progression'?{...payload,unlockLevel:null}:payload;
    return this.http.post<{rule: CharacterFeatureRule}>(this.url('feature-rules'),data);
  }
  updateRule(id: number,payload: UpdateFeatureRulePayload) { return this.http.patch<{rule: CharacterFeatureRule}>(`${this.url('feature-rules')}/${id}`,payload); }
  deleteRule(id: number) { return this.http.delete<void>(`${this.url('feature-rules')}/${id}`); }
  getResourceRules(id: number) { return this.http.get<ResourceRuleListResponse>(this.url('resource-rules'),{params:{resourceId:id}}); }
  createResourceRule(id: number,payload: CreateResourceRulePayload) { return this.http.post<{rule: TrackableResourceRule}>(this.url('resource-rules'),{...payload,resourceDefinitionId:id}); }
  updateResourceRule(id: number,payload: UpdateResourceRulePayload) { return this.http.patch<{rule: TrackableResourceRule}>(`${this.url('resource-rules')}/${id}`,payload); }
  deleteResourceRule(id: number) { return this.http.delete<void>(`${this.url('resource-rules')}/${id}`); }
}

export type ProgressionCastingMethod = { kind: 'progression'; costMode: 'fixed' | 'variable'; cost?: number; castingLevel: number; allowOverdraft: boolean; inputLabel?: string };
export interface FeatureSpellGrant {
  enabled?: boolean;
  managedResourceId?: number | null;
  resourceDefinitionId?: number | null;
  freeUses?: number;
  freeMaximumType?: 'fixed' | 'proficiency-bonus' | 'ability-modifier';
  freeScalingAbility?: string | null;
  freeMinimumMaximum?: number;
  rechargeType?: string;
  castingRules?: { version: number; methods: ({ kind: 'resource'; cost: number; castingLevel: number } | { kind: 'standard-slot' } | ProgressionCastingMethod)[] } | null;
  id: number;
  mode: 'fixed' | 'choice';
  spellId: number | null;
  spellName: string | null;
  spellLevel: number | null;
  classId: number | null;
  className: string | null;
  schools: string[];
  spellIds?: number[];
  unlockLevel: number;
  castingAbility: string | null;
}
export interface GrantCastingConfiguration {
  atWill?: boolean;
  freeUses: number;
  freeMaximumType?: 'fixed' | 'proficiency-bonus' | 'ability-modifier';
  freeScalingAbility?: string | null;
  freeMinimumMaximum?: number;
  rechargeType: 'short-rest' | 'long-rest';
  castingLevel: number;
  standardSlot: boolean;
  progression?: ProgressionCastingMethod | null;
}
export type FeatureSpellGrantPayload = (
  | { mode: 'fixed'; spellId: number; unlockLevel: number; castingAbility: string | null }
  | { mode: 'choice'; spellLevel: number; classId: number | null; schools: string[]; spellIds?: number[]; unlockLevel: number; castingAbility: string | null }) & { casting?: GrantCastingConfiguration };

export interface FeatureTemporaryEffectResponse { definition: Record<string, unknown> | null; enabled: boolean; version: number; editable: boolean; }
