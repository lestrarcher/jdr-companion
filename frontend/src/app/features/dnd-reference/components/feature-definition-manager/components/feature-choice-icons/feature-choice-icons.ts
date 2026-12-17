import { Component, computed, effect, inject, input, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { ReferenceIcon, ReferenceIconPicker } from '../../../../../../shared/components/reference-icon-picker/reference-icon-picker';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { DestroyRef } from '@angular/core';

interface ChoiceOption { key: string; name: string; groupName: string; groupKey: string }
interface Mapping { optionKey: string; iconId: number; icon: ReferenceIcon | null }
interface PostRestOption { key: string; label: string; iconId: number | null; icon: ReferenceIcon | null; description?: string; minimumCharacterLevel?: number }
interface PostRestGroup { key: string; label: string; options: PostRestOption[] }
interface ChoiceIcons { options: ChoiceOption[]; mappings: Mapping[]; postRestGroups?: PostRestGroup[] }

@Component({
  selector: 'app-feature-choice-icons',
  imports: [ReferenceIconPicker],
  templateUrl: './feature-choice-icons.html',
  styleUrl: './feature-choice-icons.scss',
})
export class FeatureChoiceIcons {
  readonly featureId = input<number | null>(null);
  readonly readOnly = input(false);
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);
  private generation = 0;
  readonly retry = signal(0);
  readonly data = signal<ChoiceIcons | null>(null);
  readonly loading = signal(false);
  readonly saving = signal(false);
  readonly error = signal('');
  readonly adding = signal(false);
  readonly query = signal('');
  readonly group = signal('');
  readonly option = signal('');
  readonly draft = signal<ReferenceIcon | null>(null);
  readonly groups = computed(() => [...new Map((this.data()?.options ?? []).map(o => [o.groupKey, o.groupName])).entries()]);
  readonly mappingGroups = computed(() => {
    const groups = new Map<string | null, {key: string | null; name: string; mappings: Mapping[]}>();
    for (const mapping of this.data()?.mappings ?? []) {
      const option = this.label(mapping.optionKey);
      const key = option?.groupKey ?? null;
      let group = groups.get(key);
      if (!group) {
        group = {key, name: option ? this.groupLabel(option.groupKey, option.groupName) : 'Autres associations', mappings: []};
        groups.set(key, group);
      }
      group.mappings.push(mapping);
    }
    return [...groups.values()];
  });
  readonly available = computed(() => (this.data()?.options ?? []).filter(o =>
    (!this.group() || o.groupKey === this.group()) &&
    !this.data()?.mappings.some(m => m.optionKey === o.key) &&
    `${o.name} ${o.groupName} ${o.key}`.toLocaleLowerCase().includes(this.query().trim().toLocaleLowerCase())));

  constructor() {
    effect(onCleanup => {
      const id = this.featureId(); this.retry();
      const generation = ++this.generation;
      this.data.set(null); this.error.set(''); this.saving.set(false);
      this.closeAdd();
      this.loading.set(id !== null);
      if (id === null) return;
      const request = this.http.get<ChoiceIcons>(this.url(id)).subscribe({
        next: data => { if (generation !== this.generation || id !== this.featureId()) return; this.data.set(data); this.loading.set(false); },
        error: () => { if (generation !== this.generation || id !== this.featureId()) return; this.error.set('Impossible de charger les associations.'); this.loading.set(false); },
      });
      onCleanup(() => request.unsubscribe());
    });
  }
  private url(id: number) { return `/api/reference/features/${id}/choice-icons`; }
  label(key: string) { return this.data()?.options.find(o => o.key === key); }
  groupLabel(key: string, name: string) {
    return this.groups().filter(g => g[1] === name).length > 1 ? `${name} — ${key}` : name;
  }
  closeAdd() {
    this.adding.set(false); this.query.set(''); this.group.set(''); this.option.set(''); this.draft.set(null);
  }
  filterGroup(value: string) { this.group.set(value); this.option.set(''); this.draft.set(null); }
  filterQuery(value: string) { this.query.set(value); this.option.set(''); this.draft.set(null); }
  selectOption(value: string) { this.option.set(value); this.draft.set(null); }
  add() {
    const icon = this.draft(); const key = this.option();
    if (icon && this.available().some(o => o.key === key)) this.save(key, icon.id, true);
  }
  change(key: string, icon: ReferenceIcon | null) {
    if (this.readOnly() || this.saving() || !this.data()?.mappings.some(m => m.optionKey === key)) return;
    if (!icon && !window.confirm('Retirer cette association conditionnelle ?')) return;
    this.save(key, icon?.id ?? null);
  }
  changePostRest(choiceKey: string, optionKey: string, icon: ReferenceIcon | null) {
    if (this.readOnly() || this.saving()) return;
    const option = this.data()?.postRestGroups?.find(g => g.key === choiceKey)?.options.find(o => o.key === optionKey);
    if (!option || option.iconId === (icon?.id ?? null)) return;
    if (!icon && !window.confirm('Retirer cette association post-repos ?')) return;
    this.save(optionKey, icon?.id ?? null, false, choiceKey);
  }
  changePostRestDescription(choiceKey: string, optionKey: string, description: string, minimumCharacterLevel: number) {
    if (this.readOnly() || this.saving()) return;
    const option = this.data()?.postRestGroups?.find(g => g.key === choiceKey)?.options.find(o => o.key === optionKey);
    if (!option) return;
    description = description.trim();
    if (!Number.isInteger(minimumCharacterLevel) || minimumCharacterLevel < 1 || minimumCharacterLevel > 20 || description.length > 4000) {
      this.error.set('Description de 4000 caractères maximum et niveau de personnage entier de 1 à 20 requis.');
      return;
    }
    if (option.description === description && option.minimumCharacterLevel === minimumCharacterLevel) return;
    this.savePayload({choiceKey, optionKey, description, minimumCharacterLevel});
  }
  private save(key: string, iconId: number | null, adding = false, choiceKey?: string) {
    this.savePayload({optionKey: key, iconId, ...(choiceKey === undefined ? {} : {choiceKey})}, adding);
  }
  private savePayload(payload: {optionKey: string; iconId?: number | null; choiceKey?: string; description?: string; minimumCharacterLevel?: number}, adding = false) {
    const id = this.featureId();
    if (id === null || this.readOnly() || this.loading() || this.saving() || !this.data()) return;
    const generation = this.generation;
    this.saving.set(true); this.error.set('');
    this.http.put<ChoiceIcons>(this.url(id), payload).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: data => {
        if (generation !== this.generation || id !== this.featureId()) return;
        this.data.set(data); this.saving.set(false);
        if (adding) this.closeAdd();
      },
      error: () => {
        if (generation !== this.generation || id !== this.featureId()) return;
        this.saving.set(false); this.error.set('Enregistrement impossible. Les associations précédentes sont conservées.');
      },
    });
  }
}
