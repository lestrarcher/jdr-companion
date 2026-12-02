import { Component, input, output } from '@angular/core';
import { CharacterProgression } from '@core/models/character.model';
import { CharacterFeatureSummary } from '@core/services/character-api.service';

@Component({ selector: 'app-progression-stages', imports: [], templateUrl: './progression-stages.html', styleUrl: './progression-stages.scss' })
export class ProgressionStages {
  readonly progression = input.required<CharacterProgression>();
  readonly stages = input.required<NonNullable<CharacterProgression['stages']>>();
  readonly selected = input<NonNullable<CharacterProgression['stages']>[number]>();
  readonly rewards = input.required<readonly CharacterFeatureSummary[]>();
  readonly stageSelected = output<number>();

}
