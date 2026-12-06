import { Component, ElementRef, computed, input, output, signal, viewChild } from '@angular/core';
import type { CharacterActiveEffectSummary } from '@core/services/character-session-state-api.service';
import { DamageAffinities, DamageAffinity, DamageAffinityKind, isDamageType } from '../../../../shared/components/damage-affinities/damage-affinities';

@Component({
  selector: 'app-character-active-effects',
  imports: [DamageAffinities],
  templateUrl: './character-active-effects.html',
  styleUrl: './character-active-effects.scss',
})
export class CharacterActiveEffects {
  readonly effects = input.required<CharacterActiveEffectSummary[]>();
  readonly readonly = input(false);
  readonly compact = input(false);
  readonly error = input<string | null>(null);
  readonly removed = output<number>();
  protected readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  protected readonly selectedId = signal<number | null>(null);
  protected readonly selected = computed(() => this.effects().find(effect => effect.id === this.selectedId()) ?? null);
  protected effectName(effect: CharacterActiveEffectSummary): string {
    return effect.name ?? ({aid: 'Aide', 'heroes-feast': 'Festin des héros'} as Record<string, string>)[effect.type] ?? effect.type;
  }
  protected readonly sections = computed(() => {
    const effect = this.selected();
    const benefits: string[] = [], restrictions: string[] = [], affinities: DamageAffinity[] = [];
    const kinds: Record<string, DamageAffinityKind> = {'damage-resistance': 'resistance', 'damage-immunity': 'immunity', 'damage-vulnerability': 'vulnerability'};
    for (const contribution of effect?.contributions ?? []) {
      const kind = kinds[contribution.type];
      if (kind && isDamageType(contribution.scope)) affinities.push({type: contribution.scope, kind, source: effect?.name ?? effect?.type});
      else if (contribution.type === 'restriction') restrictions.push(contribution.label);
      else benefits.push(contribution.label);
    }
    // Older responses keep their descriptions; no classification by text.
    if (!effect?.contributions?.length) benefits.push(...effect?.benefits ?? []);
    benefits.push(...effect?.informationalBenefits ?? []);
    if (effect && !effect.definitionVersion && effect.amount) benefits.push(`Maximum de PV : +${effect.amount}`);
    const endings = [...effect?.manualEndConditions ?? []];
    if (effect?.endOnShortRest) endings.push('Fin au repos court ou long');
    else if (effect?.endOnLongRest) endings.push('Fin au repos long');
    return {benefits: [...new Set(benefits)], restrictions: [...new Set(restrictions)], affinities, endings: [...new Set(endings)]};
  });
  protected terminateDirectly(id: number): void {
    if (!this.readonly()) this.removed.emit(id);
  }
  protected open(id: number): void {
    this.selectedId.set(id);
    this.confirming.set(null);
    this.dialog().nativeElement.showModal();
  }
  protected close(): void {
    this.dialog().nativeElement.close();
    this.selectedId.set(null);
    this.confirming.set(null);
  }
  protected readonly confirming = signal<number | null>(null);
  protected confirm(id: number): void {
    if (this.readonly()) return;
    this.confirming.set(null);
    this.removed.emit(id);
    this.close();
  }
}
