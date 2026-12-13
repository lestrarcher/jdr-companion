import { Component, computed, DestroyRef, effect, inject, input, output, signal, untracked } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subscription } from 'rxjs';
import { Spell } from '@core/models/spell.model';
import { EffectEntry } from '../../dnd-reference/components/temporary-effect-manager/effect-editor.model';
import { TemporaryEffectApi } from '../../dnd-reference/components/temporary-effect-manager/temporary-effect-api.service';

@Component({
  selector: 'app-spell-temporary-effects', imports: [FormsModule],
  templateUrl: './spell-temporary-effects.html', styleUrl: './spell-editor.scss',
})
export class SpellTemporaryEffects {
  private readonly api = inject(TemporaryEffectApi);
  private readonly destroyRef = inject(DestroyRef);
  private pending?: Subscription;
  readonly spell = input.required<Spell>();
  readonly disabled = input(false);
  readonly blocked = input(false);
  readonly unsavedSpell = input(false);
  readonly busyChange = output<boolean>();
  readonly loading = signal(false);
  readonly saving = signal(false);
  readonly error = signal('');
  readonly message = signal('');
  readonly canEdit = signal(false);
  readonly entries = signal<EffectEntry[]>([]);
  readonly selectedKey = signal('');
  readonly query = signal('');
  readonly maximumTargets = signal(1);
  readonly additionalTargets = signal(0);
  readonly associated = computed(() => this.entries().find(e => e.sourceType === 'spell' && e.sourceId === this.spell().id) ?? null);
  readonly targetingDirty = computed(() => {
    const policy = this.associated()?.definition.spellApplication;
    return !!policy && (policy.maximumTargets !== this.maximumTargets() || policy.additionalTargetsPerLevel !== this.additionalTargets());
  });
  readonly candidates = computed(() => this.entries().filter(e => e.sourceType === 'standalone' && e.definition.name.toLocaleLowerCase('fr').includes(this.query().trim().toLocaleLowerCase('fr'))));
  readonly selected = computed(() => this.entries().find(e => e.key === this.selectedKey() && e.sourceType === 'standalone') ?? null);
  readonly writable = computed(() => this.canEdit() && !this.disabled() && !this.blocked() && !this.saving() && !this.loading() && !this.unsavedSpell());
  readonly problem = computed(() => {
    const spell = this.spell();
    if (spell.edition !== '2014' || !spell.importKey || spell.level < 1) return 'Ce sort doit être une référence officielle 2014 de niveau 1 à 9.';
    if (spell.targetType === 'self') return this.maximumTargets() === 1 && this.additionalTargets() === 0 ? '' : 'Un sort personnel cible uniquement son lanceur.';
    if (spell.targetType !== 'creature') return 'Renseignez un ciblage personnel ou créature dans Incantation, puis enregistrez le sort.';
    const max = this.maximumTargets(), extra = this.additionalTargets();
    if (!Number.isInteger(max) || !Number.isInteger(extra) || max < 1 || extra < 0 || max + (9-spell.level)*extra > 12) return 'Nombre de cibles invalide : 12 au maximum au niveau 9.';
    if (!spell.multipleTargets && max !== 1) return 'Ce sort ne cible qu’une créature au niveau de base. Configurez les cibles multiples dans Incantation.';
    if (!spell.multipleTargets && extra > 0 && (spell.multipleTargetsProgression !== 'slot' || spell.multipleTargetsThreshold === null || spell.multipleTargetsThreshold > spell.level+1)) return 'Configurez dans Incantation les cibles multiples par emplacement dès le niveau suivant pour ajouter des cibles en surincantation.';
    return '';
  });

  constructor() {
    effect(() => { this.spell(); untracked(() => this.load()); });
  }
  canDiscard(): boolean {
    return !this.saving() && (!(this.selectedKey() || this.targetingDirty()) || window.confirm('Abandonner les modifications de l’effet temporaire ?'));
  }
  load(): void {
    if (this.saving()) return;
    this.pending?.unsubscribe();
    this.entries.set([]); this.selectedKey.set(''); this.query.set('');
    this.maximumTargets.set(1); this.additionalTargets.set(0);
    this.canEdit.set(false); this.error.set(''); this.message.set(''); this.loading.set(true);
    this.pending = this.api.library('official').pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: result => { this.entries.set(result.items); this.resetTargeting(); this.canEdit.set(result.canEdit === true); this.loading.set(false); },
      error: () => { this.loading.set(false); this.error.set('Chargement des effets impossible.'); },
    });
  }
  select(key: string): void {
    this.selectedKey.set(key); this.message.set(''); this.error.set('');
  }
  associate(): void {
    const entry = this.selected();
    if (!entry || !this.writable() || this.associated() || this.problem()) return;
    this.setSaving(true); this.error.set('');
    this.api.associate(entry.key, this.spell().id, entry.version, this.maximumTargets(), this.additionalTargets())
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: result => this.adopt(result, 'Effet associé au sort.'),
        error: error => this.fail(error),
      });
  }
  dissociate(): void {
    const entry = this.associated();
    if (!entry || !this.writable() || !window.confirm('Dissocier cet effet ? Les occurrences déjà actives conserveront leur définition et leurs bénéfices.')) return;
    this.setSaving(true); this.error.set('');
    this.api.dissociate(entry, this.spell().id).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: result => this.adopt(result, 'Effet dissocié. Les occurrences déjà actives sont conservées.'),
      error: error => this.fail(error),
    });
  }
  resetTargeting(): void {
    const policy = this.associated()?.definition.spellApplication;
    this.maximumTargets.set(policy?.maximumTargets ?? 1); this.additionalTargets.set(policy?.additionalTargetsPerLevel ?? 0);
  }
  saveTargeting(): void {
    const entry = this.associated();
    if (!entry || !this.writable() || !this.targetingDirty() || this.problem()) return;
    this.setSaving(true); this.error.set(''); this.message.set('');
    this.api.saveTargeting(entry, this.spell().id, this.maximumTargets(), this.additionalTargets()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: result => this.adopt(result, 'Ciblage enregistré dans une nouvelle version. Les occurrences actives sont conservées.'),
      error: error => this.fail(error),
    });
  }
  private adopt(entry: EffectEntry, message: string): void {
    this.entries.update(entries => entries.map(e => e.key === entry.key ? entry : e));
    this.resetTargeting();
    this.selectedKey.set(''); this.message.set(message); this.setSaving(false);
  }
  private fail(error: {status?: number; error?: {message?: string}}): void {
    this.error.set(error.status === 409 ? 'La relation ou la définition a changé. Rechargez les effets avant de réessayer.' : error.error?.message ?? 'Opération impossible. Rechargez les effets avant de réessayer.');
    this.setSaving(false);
  }
  private setSaving(value: boolean): void { this.saving.set(value); this.busyChange.emit(value); }
}
