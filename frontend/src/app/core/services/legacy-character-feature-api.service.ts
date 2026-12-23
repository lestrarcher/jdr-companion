import type { CommonActionGrantConfiguration } from '@core/models/common-action-grant.model';
import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { Observable } from 'rxjs';

export type FeatureActivationType =
  | 'passive'
  | 'action'
  | 'bonus_action'
  | 'reaction'
  | 'free_action'
  | 'special';

export type FeatureSourceType = 'class' | 'subclass' | 'race' | 'background' | 'feat' | 'progression';

export interface EnumChoice<T extends string = string> {
  value: T;
  label: string;
}

export interface AbilityChoice extends EnumChoice {
  abbreviation: string;
}

export interface TrackableResourceDefinition {
  consumptionType?: 'counter' | 'unlimited' | 'spell-slot';
  presentationType?: 'reserve' | 'power';
  editable?: boolean;
  id: number;
  slug: string;
  name: string;
  description: string | null;
  rechargeType: string;
  maximumType: string;
  baseMaximum: number;
  multiplier: number;
  minimumMaximum: number;
  scalingAbility: string | null;
  custom: boolean;
}

export type ResourceRuleSourceType = 'class' | 'subclass' | 'race' | 'feat';

export interface TrackableResourceRule {
  rechargeTypeOverride?: string | null;
  editable?: boolean;
  id: number;
  sourceType: ResourceRuleSourceType;
  sourceId: number;
  sourceName: string;
  unlockLevel: number;
  maximumOverride: number | null;
  maximumBonus: number;
}

export interface ResourceRuleListResponse {
  rules: TrackableResourceRule[];
}

export interface RollModifierDefinition {
  key: string;
  type: import('./character-api.service').ConditionalModifier['type'];
  scope: string;
  value?: number;
  ability?: string;
  minimum?: number;
}
export interface RollModifierScopes { skills: {value: string; label: string}[]; abilities: {value: string; label: string}[]; }
export interface DamageAffinityDefinition {
  kind: 'resistance' | 'vulnerability' | 'immunity' | 'normal';
  replacementGroup?: string | null;
  rank?: number | null;
  damageType: string;
  condition: string | null;
}
export interface CharacterFeatureDefinition {
  commonActionGrants?: CommonActionGrantConfiguration | null;
  iconId?: number | null;
  iconUrl?: string;
  damageAffinities?: DamageAffinityDefinition[];
  rollModifiers?: RollModifierDefinition[];
  editable?: boolean;
  id: number;
  slug: string;
  name: string;
  description: string | null;
  activationType: FeatureActivationType;
  activationLabel: string;
  visible: boolean;
  custom: boolean;
  resourceDefinition: TrackableResourceDefinition | null;
}

export interface CharacterFeatureRule {
  origin?: 'OFFICIAL' | 'CUSTOM';
  editable?: boolean;
  id: number;
  feature: {
    id: number;
    slug: string;
    name: string;
    activationType: FeatureActivationType;
    hasResource: boolean;
  };
  sourceType: FeatureSourceType;
  sourceId: number;
  sourceName: string;
  unlockLevel: number;
  progressionThreshold: number | null;
  displayOrder: number;
}

export interface FeatureListResponse {
  rollModifierScopes?: RollModifierScopes;
  features: CharacterFeatureDefinition[];
  resources: TrackableResourceDefinition[];
  activationTypes: EnumChoice<FeatureActivationType>[];
}

export interface ResourceListResponse {
  resources: TrackableResourceDefinition[];
  rechargeTypes: EnumChoice[];
  maximumTypes: EnumChoice[];
  abilities: AbilityChoice[];
}

export interface FeatureRuleListResponse {
  rules: CharacterFeatureRule[];
}

export interface SaveFeaturePayload {
  commonActionGrants?: CommonActionGrantConfiguration | null;
  iconId?: number | null;
  damageAffinities?: DamageAffinityDefinition[];
  rollModifiers?: RollModifierDefinition[];
  slug: string;
  name: string;
  description?: string | null;
  activationType: FeatureActivationType;
  resourceDefinitionId?: number | null;
  visible: boolean;
  custom?: boolean;
}

export interface SaveResourcePayload {
  consumptionType?: 'counter' | 'unlimited' | 'spell-slot';
  presentationType?: 'reserve' | 'power';
  slug: string;
  name: string;
  description?: string | null;
  rechargeType: string;
  maximumType: string;
  baseMaximum: number;
  multiplier: number;
  minimumMaximum: number;
  scalingAbility?: string | null;
  custom?: boolean;
}

export interface CreateResourceRulePayload {
  rechargeTypeOverride?: string | null;
  sourceType: ResourceRuleSourceType;
  sourceId: number;
  unlockLevel: number;
  maximumOverride: number | null;
  maximumBonus: number;
}

export interface UpdateResourceRulePayload {
  rechargeTypeOverride?: string | null;
  maximumOverride?: number | null;
  maximumBonus?: number;
}

export interface CreateFeatureRulePayload {
  featureDefinitionId: number;
  sourceType: FeatureSourceType;
  sourceId: number;
  unlockLevel: number;
  progressionThreshold?: number;
  displayOrder: number;
}

export interface UpdateFeatureRulePayload {
  featureDefinitionId?: number;
  sourceType?: CreateFeatureRulePayload['sourceType'];
  sourceId?: number;
  unlockLevel?: number | null;
  progressionThreshold?: number | null;
  displayOrder?: number;
}

@Injectable({ providedIn: 'root' })
export class CharacterFeatureApiService {
  private readonly http = inject(HttpClient);

  getFeatures(): Observable<FeatureListResponse>
  {
    return this.http.get<FeatureListResponse>('/api/dnd/features');
  }

  createFeature(payload: SaveFeaturePayload): Observable<{ feature: CharacterFeatureDefinition }>
  {
    return this.http.post<{ feature: CharacterFeatureDefinition }>('/api/dnd/features', payload);
  }

  updateFeature(featureId: number, payload: Partial<SaveFeaturePayload>): Observable<{ feature: CharacterFeatureDefinition }>
  {
    return this.http.patch<{ feature: CharacterFeatureDefinition }>(`/api/dnd/features/${featureId}`, payload);
  }

  getResources(): Observable<ResourceListResponse>
  {
    return this.http.get<ResourceListResponse>('/api/dnd/resources');
  }

  createResource(payload: SaveResourcePayload): Observable<{ resource: TrackableResourceDefinition }>
  {
    return this.http.post<{ resource: TrackableResourceDefinition }>('/api/dnd/resources', payload);
  }

  updateResource(resourceId: number, payload: Partial<SaveResourcePayload>): Observable<{ resource: TrackableResourceDefinition }>
  {
    return this.http.patch<{ resource: TrackableResourceDefinition }>(`/api/dnd/resources/${resourceId}`, payload);
  }

  getResourceRules(resourceId: number): Observable<ResourceRuleListResponse>
  {
    return this.http.get<ResourceRuleListResponse>(`/api/dnd/resources/${resourceId}/rules`);
  }

  createResourceRule(resourceId: number, payload: CreateResourceRulePayload): Observable<{ rule: TrackableResourceRule }>
  {
    return this.http.post<{ rule: TrackableResourceRule }>(`/api/dnd/resources/${resourceId}/rules`, payload);
  }

  updateResourceRule(ruleId: number, payload: UpdateResourceRulePayload): Observable<{ rule: TrackableResourceRule }>
  {
    return this.http.patch<{ rule: TrackableResourceRule }>(`/api/dnd/resource-rules/${ruleId}`, payload);
  }

  deleteResourceRule(ruleId: number): Observable<void> {
    return this.http.delete<void>(`/api/dnd/resource-rules/${ruleId}`);
  }

  getRules(): Observable<FeatureRuleListResponse>
  {
    return this.http.get<FeatureRuleListResponse>('/api/dnd/feature-rules');
  }

  createRule(payload: CreateFeatureRulePayload): Observable<{ rule: CharacterFeatureRule }>
  {
    return this.http.post<{ rule: CharacterFeatureRule }>('/api/dnd/feature-rules', payload);
  }

  updateRule(ruleId: number, payload: UpdateFeatureRulePayload): Observable<{ rule: CharacterFeatureRule }>
  {
    return this.http.patch<{ rule: CharacterFeatureRule }>(`/api/dnd/feature-rules/${ruleId}`, payload);
  }

  deleteRule(ruleId: number): Observable<void>
  {
    return this.http.delete<void>(`/api/dnd/feature-rules/${ruleId}`);
  }
}
