import {
  Component,
  input,
  signal,
  output,
} from '@angular/core';

import {
  CharacterProgression,
  CharacterResource,
} from '@core/models/character.model';

import { CharacterFeatureSummary } from '@core/services/character-api.service';
import { PlayerSpell } from '@core/services/character-session-state-api.service';
import { ProgressionGauge } from './components/progression-gauge/progression-gauge';
import { ProgressionActions } from './components/progression-actions/progression-actions';
import { ProgressionStages } from './components/progression-stages/progression-stages';
import { ProgressionNotes } from './components/progression-notes/progression-notes';
import { ProgressionRules } from './components/progression-rules/progression-rules';

export interface ProgressionChange {
  progressionId: string;
  change: number;
}

export interface ProgressionResourceChange {
  resourceId: string;
  change: number;
}

@Component({
  selector: 'app-character-progressions',
  imports: [ProgressionGauge, ProgressionActions, ProgressionStages, ProgressionRules, ProgressionNotes],
  templateUrl: './character-progressions.html',
  styleUrl: './character-progressions.scss',
})
export class CharacterProgressions {
  readonly readonly = input(false);
  readonly detailed = input(false);
  readonly notesBaseUrl = input('');
  readonly features = input<readonly CharacterFeatureSummary[]>([]);
  readonly spells = input<readonly PlayerSpell[]>([]);
  readonly spellRequested = output<PlayerSpell>();
  readonly castingBlocked = input(false);

  private progressionFeatures(progression: CharacterProgression) {
    return this.features().filter(feature => feature.sourceType === 'progression' && feature.sourceId === progression.definitionId);
  }

  protected visibleStageFeatures(progression: CharacterProgression, stageId: number) {
    const stages = this.accessibleStages(progression);
    return this.progressionFeatures(progression).filter(feature => {
      if (!feature.visible || feature.progressionThreshold == null) return false;
      const threshold = feature.progressionThreshold;
      const stage = stages.filter(s => s.minimumValue <= threshold).reduce<(typeof stages)[number] | undefined>(
        (latest, candidate) => !latest || candidate.minimumValue > latest.minimumValue ? candidate : latest, undefined);
      return stage?.id === stageId;
    });
  }

  protected progressionSpells(progression: CharacterProgression) {
    return this.spells().filter(spell => {
      const origin = spell.castingRulesResolution?.provenance;
      return origin?.type === 'progression' && origin.id === progression.definitionId;
    });
  }

  protected progressionResources(progression: CharacterProgression) {
    const ids = new Set(this.progressionFeatures(progression).map(feature => feature.resource?.slug));
    const linked = this.linkedResource(progression);
    if (linked) ids.add(linked.id);
    return this.resources().filter(resource => !resource.hiddenFromTracker && !resource.storedValuesConfig &&
      (ids.has(resource.id) || resource.unlockCondition?.progressionId === progression.id) &&
      (!resource.unlockCondition || this.progressions().some(candidate => candidate.id === resource.unlockCondition?.progressionId && candidate.currentValue >= resource.unlockCondition.minimumValue)))
      .sort((a, b) => a.displayOrder - b.displayOrder);
  }

  protected progressionPowers(progression: CharacterProgression) {
    return this.progressionResources(progression).filter(resource => resource.presentationType === 'power');
  }

  protected remainingResources(progression: CharacterProgression) {
    return this.progressionResources(progression).filter(resource => resource.presentationType !== 'power');
  }

  readonly slotRequested = output<{resourceId: string; slotId: string}>();
  protected availableSlots() {
    return this.resources().filter(r => /^spell-slot-[1-9]$/.test(r.id) && r.currentValue > 0);
  }
  protected accessibleStages(progression: CharacterProgression) {
    const value = progression.irreversible ? progression.maximumReached : progression.currentValue;
    const features = this.progressionFeatures(progression);
    return (progression.stages ?? []).filter(stage => value != null && value >= stage.minimumValue &&
      (progression.irreversible || stage.maximumValue == null || value <= stage.maximumValue ||
        features.some(feature => feature.visible && feature.progressionThreshold != null &&
          feature.progressionThreshold >= stage.minimumValue && feature.progressionThreshold <= stage.maximumValue!)))
      .sort((a, b) => a.minimumValue - b.minimumValue);
  }

  private readonly selectedStages = signal<Record<string, number>>({});

  protected selectedStage(progression: CharacterProgression) {
    const stages = this.accessibleStages(progression);
    return stages.find(stage => stage.id === this.selectedStages()[progression.id])
      ?? stages.reduce<(typeof stages)[number] | undefined>((latest, stage) =>
        !latest || stage.minimumValue >= latest.minimumValue ? stage : latest, undefined);
  }

  protected selectStage(progressionId: string, stageId: number): void {
    this.selectedStages.update(values => ({ ...values, [progressionId]: stageId }));
  }

  readonly progressions =
    input.required<readonly CharacterProgression[]>();

  readonly resources =
    input<readonly CharacterResource[]>([]);

  readonly progressionChanged =
    output<ProgressionChange>();

  readonly resourceChanged =
    output<ProgressionResourceChange>();

  protected linkedResource(
    progression: CharacterProgression,
  ): CharacterResource | undefined {
    const resourceId =
      progression.linkedResource?.resourceId;

    if (!resourceId) {
      return undefined;
    }

    const resource = this.resources().find(
      (candidate) =>
        candidate.id === resourceId,
    );

    if (!resource) {
      return undefined;
    }

    const condition = resource.unlockCondition;

    if (!condition) {
      return resource;
    }

    const requiredProgression =
      this.progressions().find(
        (candidate) =>
          candidate.id ===
          condition.progressionId,
      );

    if (
      !requiredProgression ||
      requiredProgression.currentValue <
        condition.minimumValue
    ) {
      return undefined;
    }

    return resource;
  }


}
