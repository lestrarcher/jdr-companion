import { Component, DestroyRef, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import {
  CharacterSessionStateApiService, PostRestChoicesView, PostRestProficiencyOption,
} from '@core/services/character-session-state-api.service';

type MasteryRule = PostRestChoicesView['proficiencies'][number];

@Component({
  selector: 'app-post-rest-choices-modal',
  templateUrl: './post-rest-choices-modal.html',
  styleUrl: './post-rest-choices-modal.scss',
})
export class PostRestChoicesModal implements OnInit {
  readonly accessToken = input.required<string>();
  readonly refreshed = output<void>();

  private readonly api = inject(CharacterSessionStateApiService);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly view = signal<PostRestChoicesView | null>(null);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly states = signal<Record<string, string>>({});
  protected readonly masteries = signal<Record<number, (number | null)[]>>({});

  protected readonly showDescriptions = computed(() => this.view()?.states.some(group => this.hasDescriptions(group)) ?? false);

  protected readonly complete = computed(() => {
    const view = this.view();
    if (!view?.pending || !view.token) return false;
    if (!view.states.every(group => group.options.some(option => option.key === this.states()[group.key]))) return false;
    const ids = new Set<number>();
    for (const rule of view.proficiencies) {
      const selected = this.masteries()[rule.ruleId] ?? [];
      if (selected.length !== rule.choiceCount) return false;
      for (const id of selected) {
        if (id === null || ids.has(id) || !rule.options.some(option => option.id === id)) return false;
        ids.add(id);
      }
    }
    return true;
  });

  ngOnInit(): void { this.load(); }

  protected load(message: string | null = null): void {
    if (this.loading() || this.saving()) return;
    this.loading.set(true);
    this.error.set(message);
    this.api.getPostRestChoices(this.accessToken()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: view => {
        this.adopt(view);
        this.loading.set(false);
        if (!view.pending) this.refreshed.emit();
      },
      error: () => { this.loading.set(false); this.error.set('Impossible de charger les choix. Réessaie.'); },
    });
  }

  private adopt(view: PostRestChoicesView): void {
    const states: Record<string, string> = {};
    for (const group of view.states) {
      if (group.selected && group.options.some(option => option.key === group.selected)) states[group.key] = group.selected;
    }
    const masteries: Record<number, (number | null)[]> = {};
    const used = new Set<number>();
    for (const rule of view.proficiencies) {
      const selected: number[] = [];
      for (const id of rule.selectedIds) {
        if (selected.length >= rule.choiceCount) break;
        if (used.has(id) || !rule.options.some(option => option.id === id)) continue;
        selected.push(id);
        used.add(id);
      }
      masteries[rule.ruleId] = Array.from({ length: rule.choiceCount }, (_, index) => selected[index] ?? null);
    }
    this.states.set(states);
    this.masteries.set(masteries);
    this.view.set(view);
  }

  protected hasDescriptions(group: PostRestChoicesView['states'][number]): boolean {
    return group.options.some(option => !!option.description);
  }

  protected selectState(key: string, optionKey: string): void {
    if (this.saving()) return;
    this.states.update(current => ({ ...current, [key]: optionKey }));
  }

  protected selectMastery(ruleId: number, index: number, event: Event): void {
    if (this.saving()) return;
    const value = (event.target as HTMLSelectElement).value;
    const id = value === '' ? null : Number(value);
    this.masteries.update(current => ({
      ...current, [ruleId]: current[ruleId].map((previous, slot) => slot === index ? id : previous),
    }));
  }

  protected isUsedElsewhere(id: number, ruleId: number, index: number): boolean {
    return Object.entries(this.masteries()).some(([key, ids]) =>
      ids.some((selected, slot) => selected === id && (Number(key) !== ruleId || slot !== index)));
  }

  protected optionGroups(rule: MasteryRule): { label: string; options: PostRestProficiencyOption[] }[] {
    const labels: Record<string, string> = { WEAPON: 'Armes', TOOL: 'Outils', SKILL: 'Compétences',
      WEAPON_GROUP: 'Groupes d’armes', ARMOR: 'Armures', SAVING_THROW: 'Jets de sauvegarde' };
    const groups = new Map<string, PostRestProficiencyOption[]>();
    for (const option of rule.options) {
      const label = labels[option.type] ?? 'Autres';
      const options = groups.get(label) ?? [];
      options.push(option);
      groups.set(label, options);
    }
    return [...groups].map(([label, options]) => ({ label, options: options.sort((a, b) => a.name.localeCompare(b.name, 'fr')) }))
      .sort((a, b) => a.label.localeCompare(b.label, 'fr'));
  }

  protected confirm(): void {
    const view = this.view();
    if (!view?.token || !this.complete() || this.saving() || this.loading()) return;
    this.error.set(null);
    this.saving.set(true);
    this.api.confirmPostRestChoices(this.accessToken(), {
      token: view.token,
      states: view.states.map(group => ({ key: group.key, optionKey: this.states()[group.key] })),
      proficiencies: view.proficiencies.map(rule => ({
        ruleId: rule.ruleId, proficiencyIds: this.masteries()[rule.ruleId].filter((id): id is number => id !== null),
      })),
    }).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: confirmed => {
        this.saving.set(false);
        this.adopt(confirmed);
        if (!confirmed.pending) this.refreshed.emit();
      },
      error: error => {
        this.saving.set(false);
        // The confirmation may have reached the server even after a network error.
        // Reload explicitly rather than offering a stale token as a valid retry.
        this.error.set(error.status === 409
          ? 'Les choix ont changé. Recharge les données avant de valider.'
          : error.error?.message ?? 'La confirmation a échoué. Vérifie les choix avant de réessayer.');
        if (error.status === 409 || error.status === 0) this.view.set(null);
      },
    });
  }
}
