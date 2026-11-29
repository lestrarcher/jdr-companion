import { CharacterApiResponse } from '@core/services/character-api.service';
import { DashboardCharacterSessionState } from '@core/services/character-session-state-api.service';

export interface SessionCharacterView {
  character: CharacterApiResponse;
  sessionState: DashboardCharacterSessionState | null;
  participating: boolean;
}

export interface MaximumHitPointAdjustment {
  character: SessionCharacterView;
  amount: number;
  direction: -1 | 1;
}

export interface ActiveEffectTermination {
  character: SessionCharacterView;
  effectId: number;
}
