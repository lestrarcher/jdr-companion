import { Component, input, output } from '@angular/core';
import type { TemporaryEffectActivation as Activation } from '@core/services/character-api.service';

@Component({
  selector: 'app-temporary-effect-activation',
  template: `@if (activation(); as action) {
    <button type="button" [disabled]="readonly() || !!action.unavailableReason"
      (click)="activate()">{{ action.target && action.target !== 'self' ? 'Attribuer' : 'Activer' }}</button>
    @if (action.die) { <small>{{ action.die }}</small> }
    @if (action.unlimited) { <small>Utilisations illimitées</small> }
    @if (action.unavailableReason) { <small role="status">{{ action.unavailableReason }}</small> }
  }`,
  styles: `
    :host { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
    button { color: #f4ead5; background: #232837; border: 1px solid #a78b5980; border-radius: .3rem; padding: .45rem .7rem; font: inherit; cursor: pointer; }
    button:disabled { cursor: default; opacity: .5; }
    button:focus-visible { outline: 2px solid #dfbf80; outline-offset: 2px; }
    small { color: #cdb482; font-size: .75rem; }
  `,
})
export class TemporaryEffectActivation {
  readonly activation = input<Activation | null>(null);
  readonly readonly = input(false);
  readonly activated = output<string>();
  activate(): void {
    const action = this.activation();
    if (action && !this.readonly() && !action.unavailableReason) this.activated.emit(action.key);
  }
}
