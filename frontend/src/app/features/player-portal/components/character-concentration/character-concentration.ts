import { Component, input, output } from '@angular/core';
import { ActiveConcentration } from '@core/services/character-session-state-api.service';

@Component({
  selector: 'app-character-concentration',
  template: `@if (concentration(); as active) {
    <section aria-label="Concentration active">
      <i class="bi bi-bullseye" aria-hidden="true"></i>
      <div><h2>Concentration active</h2><strong>{{ active.name }}</strong></div>
      <button type="button" [disabled]="readonly()" (click)="ended.emit(active.id)" title="Terminer la concentration et ses effets chez tous les bénéficiaires">Terminer</button>
    </section>
  }`,
  styleUrl: './character-concentration.scss',
})
export class CharacterConcentration {
  readonly concentration = input<ActiveConcentration | null>(null);
  readonly readonly = input(false);
  readonly ended = output<string>();
}
