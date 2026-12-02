import { Component, input, output, signal } from '@angular/core';
import { CharacterProgression, CharacterResource, ProgressionStateIndicator } from '@core/models/character.model';
import type { ProgressionChange, ProgressionResourceChange } from '../../character-progressions';

@Component({ selector: 'app-progression-gauge', imports: [], templateUrl: './progression-gauge.html', styleUrl: './progression-gauge.scss' })
export class ProgressionGauge {
  readonly progression = input.required<CharacterProgression>();
  readonly readonly = input(false);
  readonly detailed = input(false);
  readonly linked = input<CharacterResource>();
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
