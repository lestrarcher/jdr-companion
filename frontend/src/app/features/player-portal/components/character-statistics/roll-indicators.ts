import { Component, computed, input } from '@angular/core';
import type { ConditionalModifier } from '@core/services/character-api.service';
import { resolveRollModifiers, type RollCategory } from './roll-modifiers';

@Component({
  selector: 'app-roll-indicators',
  template: `@if (resolved().state !== 'normal') {
    <span class="roll-indicator" [class.disadvantage]="resolved().state === 'disadvantage'" [class.cancelled]="resolved().state === 'cancelled'"
      tabindex="0" role="img" [attr.aria-label]="resolved().indicatorLabel" [title]="resolved().indicatorLabel">{{ resolved().state === 'advantage' ? '▲' : resolved().state === 'disadvantage' ? '▼' : '↔' }}</span>
  }`,
  styles: `:host { display: inline; } .roll-indicator { color: #75d991; font-size: .7rem; margin-inline-start: .35rem; cursor: help; } .disadvantage { color: #f27b7b; } .cancelled { color: #b9b5c1; }`,
})
export class RollIndicators {
  readonly modifiers = input<ConditionalModifier[]>([]);
  readonly scopes = input.required<string[]>();
  readonly category = input.required<RollCategory>();
  readonly ability = input<string>();
  readonly resolved = computed(() => resolveRollModifiers(this.modifiers(), {category: this.category(), scopes: this.scopes(), ability: this.ability()}));
}
