import { Component, computed, input } from '@angular/core';
import type { ConditionalModifier } from '@core/services/character-api.service';

@Component({
  selector: 'app-roll-indicators',
  template: `@for (indicator of indicators(); track indicator.kind) {
    <span class="roll-indicator" [class.disadvantage]="indicator.kind === 'disadvantage'"
      tabindex="0" role="img" [attr.aria-label]="indicator.label" [title]="indicator.label">{{ indicator.kind === 'advantage' ? '▲' : '▼' }}</span>
  }`,
  styles: `:host { display: inline; } .roll-indicator { color: #75d991; font-size: .7rem; margin-inline-start: .35rem; cursor: help; } .disadvantage { color: #f27b7b; }`,
})
export class RollIndicators {
  readonly modifiers = input<ConditionalModifier[]>([]);
  readonly scopes = input.required<string[]>();
  readonly category = input.required<'skill' | 'saving-throw'>();
  readonly indicators = computed(() => ['advantage', 'disadvantage'].flatMap(kind => {
    const sources = [...new Set(this.modifiers().filter(m => m.type === `${this.category()}-${kind}` && this.scopes().includes(m.scope)).map(m => m.source))];
    return sources.length ? [{kind, label: `${kind === 'advantage' ? 'Avantage' : 'Désavantage'} : ${sources.join(', ')}`}] : [];
  }));
}
