import {
  Component,
  input,
  signal,
  output,
} from '@angular/core';

import {
  CharacterProgression,
  CharacterResource,
  ProgressionStateIndicator,
} from '@core/models/character.model';

import { CharacterFeatureSummary } from '@core/services/character-api.service';
import { PlayerSpell } from '@core/services/character-session-state-api.service';
import { SpellQuickList } from '../spell-quick-list/spell-quick-list';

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
  imports: [SpellQuickList],
  templateUrl: './character-progressions.html',
  styleUrl: './character-progressions.scss',
})
export class CharacterProgressions {
  readonly readonly = input(false);
  readonly detailed = input(false);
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
  protected useSlot(resource: CharacterResource, slotId: string, dialog: HTMLDialogElement): void {
    if (this.readonly() || this.castingBlocked()) return;
    this.slotRequested.emit({resourceId: resource.id, slotId});
    dialog.close();
  }

  protected openAbility(dialog: HTMLDialogElement): void {
    dialog.showModal();
  }

  protected useAbility(resource: CharacterResource, dialog: HTMLDialogElement): void {
    if (this.readonly() || (resource.consumptionType && resource.consumptionType !== 'counter') || resource.currentValue <= 0) return;
    this.consumeLinkedResource(resource);
    dialog.close();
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

  private readonly bulkValues = signal<
    Record<
      string,
      {
        gain: number;
        spend: number;
      }
    >
  >({});

  protected bulkValue(
    progressionId: string,
    type: 'gain' | 'spend',
  ): number {
    return (
      this.bulkValues()[progressionId]?.[
        type
      ] ?? 0
    );
  }

  protected updateBulkValue(
    progressionId: string,
    type: 'gain' | 'spend',
    event: Event,
  ): void {
    if (this.readonly()) return;
    const input =
      event.target as HTMLInputElement;

    const value = Number.isFinite(
      input.valueAsNumber,
    )
      ? Math.max(
          0,
          Math.floor(input.valueAsNumber),
        )
      : 0;

    const previous =
      this.bulkValues()[progressionId] ?? {
        gain: 0,
        spend: 0,
      };

    this.bulkValues.update((values) => ({
      ...values,

      [progressionId]: {
        ...previous,
        [type]: value,
      },
    }));
  }

  protected submitBulkChange(
    progressionId: string,
    type: 'gain' | 'spend',
  ): void {
    if (this.readonly()) return;
    const value = this.bulkValue(
      progressionId,
      type,
    );

    if (value <= 0) {
      return;
    }

    this.applyBulkChange(
      progressionId,
      value,
      type === 'gain' ? 1 : -1,
    );

    const previous =
      this.bulkValues()[progressionId] ?? {
        gain: 0,
        spend: 0,
      };

    this.bulkValues.update((values) => ({
      ...values,

      [progressionId]: {
        ...previous,
        [type]: 0,
      },
    }));
  }

  protected changeProgression(
    progressionId: string,
    change: number,
  ): void {
    if (this.readonly()) return;
    if (
      !Number.isFinite(change) ||
      change === 0
    ) {
      return;
    }

    this.progressionChanged.emit({
      progressionId,
      change,
    });
  }

  protected applyBulkChange(
    progressionId: string,
    rawValue: number,
    direction: 1 | -1,
  ): void {
    if (this.readonly()) return;
    if (
      !Number.isFinite(rawValue) ||
      rawValue <= 0
    ) {
      return;
    }

    const amount = Math.floor(rawValue);

    this.changeProgression(
      progressionId,
      amount * direction,
    );
  }

  protected currentState(
    progression: CharacterProgression,
  ): ProgressionStateIndicator | undefined {
    return progression.states?.find(
      (state) => {
        const reachesMinimum =
          progression.currentValue >=
          state.minimumValue;

        const staysBelowMaximum =
          state.maximumValue === undefined ||
          progression.currentValue <=
            state.maximumValue;

        return (
          reachesMinimum &&
          staysBelowMaximum
        );
      },
    );
  }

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

  protected consumeLinkedResource(
    resource: CharacterResource,
  ): void {
    if (this.readonly()) return;
    if ((resource.consumptionType && resource.consumptionType !== 'counter') || resource.currentValue <= 0) {
      return;
    }

    this.resourceChanged.emit({
      resourceId: resource.id,
      change: -1,
    });
  }
}
