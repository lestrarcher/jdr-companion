import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { Observable, map } from 'rxjs';
import type { SpellCastingAvailability } from '../models/spell-cast.model';
import type { ControlledCreatureSummary } from '../models/controlled-creature.model';

import {
  CharacterSessionStatePayload,
} from '@core/mappers/character-api.mapper';

import {
  CharacterProfile,
  LevelUpOptions,
  LevelUpPayload,
  LevelUpResponse,
} from '@core/services/character-api.service';

import {
  CampaignConfigurationKey,
} from '@core/services/campaign-api.service';

export interface CharacterActionSummary {
  slug: string;
  name: string;
  description: string | null;
  handlerType: string;
  requiresPreparation: boolean;
  budget?: number | null;
}

export interface CharacterActionsState {
  prepared: string[];
  preparationPending: boolean;
}

export interface CharacterActiveEffectSummary {
  iconUrl?: string;
  die?: string | null;
  consumable?: boolean;
  informationalBenefits?: string[];
  concentration?: boolean;
  contributions?: Array<{key: string; type: string; scope?: string; label: string}>;
  manualEndConditions?: string[];
  name?: string;
  definitionVersion?: number | null;
  durationLabel?: string | null;
  benefits?: string[];
  exclusionReason?: string | null;
  manualRemoval?: boolean;
  endOnShortRest?: boolean;
  endOnLongRest?: boolean;
  id: number;
  type: string;
  amount: number;
  sourceCharacter: {
    id: number;
    name: string;
  } | null;
}

export interface CharacterActionTarget {
  id: number;
  name: string;
}

interface CharacterActionTargetsResponse {
  targets: CharacterActionTarget[];
}

export interface PlayerSpell {
  temporaryEffect?: {key: string; target?: 'self' | 'character'; targeting: {baseLevel: number; maximumTargets: number; additionalTargetsPerLevel: number}};
  castingRulesResolution?: { provenance?: { type: string; id: number; ruleIds: number[] } | null };
  castingAvailability?: SpellCastingAvailability;
  key?: string;
  policyId?: number | null;
  alwaysPrepared?: boolean;
  details?: {
    iconUrl?: string;
    importKey?: string | null;
    hasInvocationRule?: boolean;
    targetType?: 'self' | 'creature' | 'object' | 'area' | 'special' | null;
    multipleTargets?: boolean;
    multipleTargetsProgression?: 'slot' | 'character' | null;
    multipleTargetsThreshold?: number | null;
    description: string; higherLevels: string | null; castingTime: string; range: string; duration: string;
    verbal: boolean; somatic: boolean; material: boolean; materialDescription: string | null;
    concentration: boolean; ritual: boolean;
  };
  spellId: number;
  name: string;
  level: number | null;
  school: string | null;
  source: string;
  sourceType: 'class' | 'subclass' | 'feature' | 'item';
  itemGrant?: {
    ownedItemId: number;
    grantId: number;
    activation: 'possession' | 'equipped' | 'attuned';
    active: boolean;
    costMode: 'charges' | 'limited';
    cost: number;
    currentCharges: number | null;
    usesPerReset: number | null;
    remainingUses: number | null;
    resetTrigger: 'dawn' | 'short-rest' | 'long-rest' | 'manual' | null;
    castingSupported: boolean;
  };
  castingAbility: string | null;
  spellSaveDc: number | null;
  spellAttackBonus: number | null;
  known: boolean;
  inSpellbook: boolean;
  prepared: boolean | null;
}

export interface ActiveConcentration { id: string; spellId: number; name: string; }

export interface PostRestActiveState {
  key: string;
  featureKey: string;
  label: string;
  optionKey: string;
  optionLabel: string;
}

export interface PostRestProficiencyOption {
  id: number;
  slug: string;
  name: string;
  type: string;
}

export interface PostRestChoicesView {
  pending: boolean;
  token: string | null;
  states: Array<{
    key: string;
    label: string;
    featureKey: string;
    selected: string | null;
    options: Array<{ key: string; label: string; iconUrl?: string; description?: string; minimumCharacterLevel?: number; descriptionUnlocked?: boolean }>;
  }>;
  proficiencies: Array<{
    ruleId: number;
    label: string;
    featureKey: string;
    choiceCount: number;
    selectedIds: number[];
    options: PostRestProficiencyOption[];
  }>;
}

export interface PostRestChoicesConfirmation {
  token: string;
  states: Array<{ key: string; optionKey: string }>;
  proficiencies: Array<{ ruleId: number; proficiencyIds: number[] }>;
}

export interface CharacterSessionStateApiResponse {
  hasControlledCreatures?: boolean;
  postRestChoicesPending?: boolean;
  postRestStates?: PostRestActiveState[];
  concentration?: ActiveConcentration | null;
  spells: PlayerSpell[];
  id: number;
  revision: number;

  campaign: {
    id: number;
    configurationKey: CampaignConfigurationKey;
  };

  session: {
    id: number;
    name: string;
    status: 'draft' | 'live' | 'closed';
  };

  activeEffects: CharacterActiveEffectSummary[];

  character: CharacterProfile;
  participating: boolean;
  levelUpAllowed: boolean;
  state: CharacterSessionStatePayload;
  accessToken?: string;
  updatedAt: string;
}

interface CharacterSessionStateListResponse {
  states: CharacterSessionStateApiResponse[];
}

/** MJ cards and details; full mutation responses remain structurally compatible. */
export type DashboardCharacterSessionState = Omit<CharacterSessionStateApiResponse, 'character' | 'spells'> & {
  controlledCreatureCount?: number;
  controlledCreatures?: ControlledCreatureSummary[];
  character: Pick<CharacterProfile, 'id' | 'name' | 'hitPoints' | 'resources' | 'progressions'>;
};

@Injectable({
  providedIn: 'root',
})
export class CharacterSessionStateApiService {
  endConcentration(accessToken: string, id: string) {
    return this.http.delete<CharacterSessionStateApiResponse>(`${this.apiUrl}/public/characters/${encodeURIComponent(accessToken)}/concentration/${encodeURIComponent(id)}`);
  }

  endCharacterConcentration(sessionId: number, characterId: number, id: string) {
    return this.http.delete<CharacterSessionStateApiResponse>(`${this.apiUrl}/sessions/${sessionId}/characters/${characterId}/concentration/${encodeURIComponent(id)}`);
  }
  setInspiration(sessionId: number, characterId: number, inspiration: boolean, revision: number): Observable<CharacterSessionStateApiResponse> {
    return this.http.patch<CharacterSessionStateApiResponse>(
      `${this.apiUrl}/sessions/${sessionId}/characters/${characterId}/inspiration`,
      { inspiration, revision },
    );
  }
  private readonly http = inject(HttpClient);
  private readonly apiUrl = '/api';

  list(sessionId: number): Observable<CharacterSessionStateApiResponse[]> {
    return this.http
      .get<CharacterSessionStateListResponse>(
        `${this.apiUrl}/sessions/${sessionId}/characters`,
      )
      .pipe(map(response => response.states));
  }

  listDashboard(sessionId: number): Observable<DashboardCharacterSessionState[]> {
    return this.http
      .get<{ states: DashboardCharacterSessionState[] }>(
        `${this.apiUrl}/sessions/${sessionId}/characters/dashboard`,
      )
      .pipe(map(response => response.states));
  }

  create(
    sessionId: number,
    characterId: number,
  ): Observable<CharacterSessionStateApiResponse> {
    return this.http.post<CharacterSessionStateApiResponse>(
      `${this.apiUrl}/sessions/${sessionId}/characters/${characterId}`,
      {},
    );
  }

  remove(
    sessionId: number,
    characterId: number,
  ): Observable<CharacterSessionStateApiResponse> {
    return this.http.delete<CharacterSessionStateApiResponse>(
      `${this.apiUrl}/sessions/${sessionId}/characters/${characterId}`,
    );
  }

  removeActiveEffect(accessToken: string, effectId: number): Observable<CharacterSessionStateApiResponse> {
    return this.http.delete<CharacterSessionStateApiResponse>(
      `${this.apiUrl}/public/characters/${encodeURIComponent(accessToken)}/active-effects/${effectId}`,
    );
  }

  activateTemporaryEffect(accessToken: string, key: string, revision: number, targetCharacterId?: number, checksConfirmed = false): Observable<CharacterSessionStateApiResponse> {
    return this.http.post<CharacterSessionStateApiResponse>(`/api/public/characters/${encodeURIComponent(accessToken)}/temporary-effects/${encodeURIComponent(key)}`, {
      revision, ...(targetCharacterId === undefined ? {} : { targetCharacterId, checksConfirmed }),
    });
  }

  getPostRestChoices(accessToken: string): Observable<PostRestChoicesView> {
    return this.http.get<PostRestChoicesView>(`${this.apiUrl}/public/characters/${encodeURIComponent(accessToken)}/post-rest-choices`);
  }

  confirmPostRestChoices(accessToken: string, confirmation: PostRestChoicesConfirmation): Observable<PostRestChoicesView> {
    return this.http.post<PostRestChoicesView>(`${this.apiUrl}/public/characters/${encodeURIComponent(accessToken)}/post-rest-choices`, confirmation);
  }

  getByAccessToken(
    accessToken: string,
  ): Observable<CharacterSessionStateApiResponse> {
    return this.http.get<CharacterSessionStateApiResponse>(
      `${this.apiUrl}/public/characters/${accessToken}`,
    );
  }

  getLevelUpOptions(
    accessToken: string,
    classId?: number,
    subclassId?: number | null,
  ): Observable<LevelUpOptions> {
    const params: Record<string, string> = {};
    if (classId !== undefined) params['classId'] = String(classId);
    if (subclassId != null) params['subclassId'] = String(subclassId);
    return this.http.get<LevelUpOptions>(
      `${this.apiUrl}/public/characters/${accessToken}/level-up/options`,
      { params },
    );
  }

  levelUp(
    accessToken: string,
    payload: LevelUpPayload,
  ): Observable<LevelUpResponse> {
    return this.http.post<LevelUpResponse>(
      `${this.apiUrl}/public/characters/${accessToken}/level-up`,
      payload,
    );
  }

  updateByAccessToken(
    accessToken: string,
    state: CharacterSessionStatePayload,
    revision: number,
  ): Observable<CharacterSessionStateApiResponse> {
    return this.http.patch<CharacterSessionStateApiResponse>(
      `${this.apiUrl}/public/characters/${accessToken}`,
      { state, revision },
    );
  }

  setLevelUpPermission(sessionId: number, characterId: number, allowed: boolean): Observable<CharacterSessionStateApiResponse>
  {
    return this.http.patch<CharacterSessionStateApiResponse>(`${this.apiUrl}/sessions/${sessionId}/characters/${characterId}/level-up-permission`, { allowed });
  }

  adjustMaximumHitPoints(sessionId: number, characterId: number, delta: number ): Observable<CharacterSessionStateApiResponse>
  {
    return this.http.post<CharacterSessionStateApiResponse>(`${this.apiUrl}/sessions/${sessionId}/characters/${characterId}/hit-points/maximum-adjustment`, { delta });
  }

  updatePreparedActions(accessToken: string, prepared: string[], revision: number): Observable<CharacterSessionStateApiResponse>
  {
    return this.http.patch<CharacterSessionStateApiResponse>(`${this.apiUrl}/public/characters/${accessToken}/actions/prepared`, { prepared, revision });
  }

  getActionTargets(accessToken: string): Observable<CharacterActionTarget[]>
  {
    return this.http.get<CharacterActionTargetsResponse>(`${this.apiUrl}/public/characters/${accessToken}/action-targets`)
      .pipe(map(response => response.targets));
  }

  createFlexibleCastingSlot(accessToken: string, level: number, revision: number): Observable<CharacterSessionStateApiResponse> {
    return this.http.post<CharacterSessionStateApiResponse>(`${this.apiUrl}/public/characters/${accessToken}/actions/flexible-casting/create-spell-slot`, { level, revision });
  }

  convertFlexibleCastingSlot(accessToken: string, level: number, revision: number): Observable<CharacterSessionStateApiResponse> {
    return this.http.post<CharacterSessionStateApiResponse>(`${this.apiUrl}/public/characters/${accessToken}/actions/flexible-casting/convert-spell-slot`, { level, revision });
  }

  recoverArcaneSlots(accessToken: string, slots: Record<number, number>, revision: number): Observable<CharacterSessionStateApiResponse> {
    return this.http.post<CharacterSessionStateApiResponse>(`${this.apiUrl}/public/characters/${accessToken}/actions/arcane-recovery`, { slots, revision });
  }

  endActiveEffect(sessionId: number, characterId: number, effectId: number): Observable<CharacterSessionStateApiResponse>
  {
    return this.http.delete<CharacterSessionStateApiResponse>(`${this.apiUrl}/sessions/${sessionId}/characters/${characterId}/active-effects/${effectId}`);
  }
}
