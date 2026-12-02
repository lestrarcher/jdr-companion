import { Component, input } from '@angular/core';
import { CharacterProgression } from '@core/models/character.model';

@Component({ selector: 'app-progression-rules', imports: [], templateUrl: './progression-rules.html', styleUrl: './progression-rules.scss' })
export class ProgressionRules {
  readonly progression = input.required<CharacterProgression>();
  protected readonly ruleDirections = ['gain', 'loss'] as const;

  protected adjustmentRules(progression: CharacterProgression, direction: 'gain' | 'loss') {
    return (progression.adjustmentRules ?? []).filter(rule => rule.direction === direction)
      .sort((a, b) => a.displayOrder - b.displayOrder || a.id - b.id);
  }


}
