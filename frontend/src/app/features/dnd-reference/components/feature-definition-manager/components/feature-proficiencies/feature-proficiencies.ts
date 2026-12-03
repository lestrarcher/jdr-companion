import { Component, input, inject, effect, signal, untracked, DestroyRef } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { shareReplay, switchMap } from 'rxjs';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import type { FeatureDefinitionManager } from '../../feature-definition-manager';

type EditorContext = Pick<FeatureDefinitionManager, 'deleteProficiency' | 'contextReadOnly' | 'filteredProficiencies' | 'loadProficiencyRule' | 'proficiencyBusy' | 'proficiencyCount' | 'proficiencyFeatureId' | 'proficiencyLabel' | 'proficiencyMessage' | 'proficiencyOptionIds' | 'proficiencyRuleId' | 'proficiencyRules' | 'proficiencyType' | 'proficiencyTypes' | 'saveProficiency' | 'selectedFeatureId' | 'setProficiencyType' | 'toggleProficiency'>;

interface LanguageOption { id: number; name: string; slug: string; category: string; }
interface LanguageRule { id: number; label: string; choiceCount: number; options: LanguageOption[]; }

@Component({
  selector: 'app-feature-proficiencies',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './feature-proficiencies.html',
  styleUrl: './feature-proficiencies.scss',
})
export class FeatureProficiencies {
  readonly editor = input.required<EditorContext>();
  private readonly http = inject(HttpClient);
  private readonly languageBase = '/api/reference/custom/feature-languages';
  private readonly destroyRef = inject(DestroyRef);
  private readonly definitions = this.http.get<{definitions: LanguageOption[]}>(`${this.languageBase}/definitions`).pipe(shareReplay({bufferSize: 1, refCount: false}));
  protected readonly languageOptions = signal<LanguageOption[]>([]);
  protected readonly languageRules = signal<LanguageRule[]>([]);
  protected readonly languageBusy = signal(false);
  protected readonly languageMessage = signal('');
  protected languageRuleId: number | null = null;
  protected languageLabel = '';
  protected languageCount = 0;
  protected languageIds: number[] = [];
  private activeDialog: HTMLDialogElement | null = null;
  protected editing = false;
  protected get busy() { return this.languageBusy() || this.proficiencyBusy(); }
  protected get cards() {
    return [
      ...this.proficiencyRules().map(rule => ({...rule, key: `proficiency:${rule.id}`, category: [...new Set(rule.options.map(option => this.categoryLabel(option.type)))].join(', ')})),
      ...this.languageRules().map(rule => ({...rule, key: `language:${rule.id}`, category: 'Langues'})),
    ];
  }
  protected openRule(dialog: HTMLDialogElement, key: string | null = null) {
    if (this.contextReadOnly || this.busy) return;
    this.selectRule(key);
    this.languageMessage.set('');
    this.proficiencyMessage.set('');
    this.editing = key !== null;
    this.activeDialog = dialog;
    dialog.showModal();
  }
  protected closeRule() {
    this.activeDialog?.close();
    this.activeDialog = null;
  }
  protected removeCard(key: string) {
    if (this.contextReadOnly || this.busy) return;
    this.selectRule(key);
    this.deleteRule();
  }
  constructor() {
    effect((onCleanup) => {
      const id = this.editor().selectedFeatureId();
      // Only the feature identity is reactive, not signals read while resetting the form.
      untracked(() => {
        this.closeRule();
        this.languageMode.set(false);
        this.languageRules.set([]);
        this.loadLanguageRule(null);
        this.languageMessage.set('');
        this.languageBusy.set(false);
        if (id === null) return;
        this.languageBusy.set(true);
        const sub = this.http.get<{rules: LanguageRule[]}>(`${this.languageBase}/${id}`).subscribe({
          next: r => { this.languageRules.set(r.rules); this.languageBusy.set(false); },
          error: () => { this.languageMessage.set('Impossible de charger les langues.'); this.languageBusy.set(false); },
        });
        const defs = this.definitions.subscribe({
          next: r => this.languageOptions.set(r.definitions),
          error: () => this.languageMessage.set('Catalogue des langues indisponible.'),
        });
        onCleanup(() => { sub.unsubscribe(); defs.unsubscribe(); });
      });
    });
  }
  protected loadLanguageRule(id: number | null) {
    const rule = this.languageRules().find(r => r.id === id);
    this.languageRuleId = rule?.id ?? null;
    this.languageLabel = rule?.label ?? '';
    this.languageCount = rule?.choiceCount ?? 0;
    this.languageIds = rule?.options.map(o => Number(o.id)) ?? [];
  }
  protected toggleLanguage(id: number, checked: boolean) {
    this.languageIds = checked ? [...new Set([...this.languageIds, id])] : this.languageIds.filter(i => i !== id);
  }
  protected saveLanguage() {
    const id = this.editor().selectedFeatureId();
    if (id === null || this.contextReadOnly || this.languageBusy()) return;
    this.languageBusy.set(true);
    this.languageMessage.set('');
    this.http.post(`${this.languageBase}/${id}`, { ...(this.languageRuleId === null ? {} : {id: this.languageRuleId}), label: this.languageLabel, choiceCount: Number(this.languageCount), optionIds: this.languageIds }).pipe(
      switchMap(() => this.http.get<{rules: LanguageRule[]}>(`${this.languageBase}/${id}`)),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe({
      next: r => {
        if (this.selectedFeatureId() !== id) return;
        this.languageRules.set(r.rules);
        this.loadLanguageRule(null);
        this.languageBusy.set(false);
        this.languageMessage.set('Langues enregistrées.');
        this.closeRule();
      },
      error: e => { if (this.selectedFeatureId() !== id) return; this.languageBusy.set(false); this.languageMessage.set(e.error?.detail ?? e.error?.message ?? 'Enregistrement ou actualisation impossible.'); },
    });
  }
  protected deleteRule() {
    if (!this.languageMode()) { this.editor().deleteProficiency(); return; }
    const featureId = this.selectedFeatureId();
    const ruleId = this.languageRuleId;
    if (featureId === null || ruleId === null || this.contextReadOnly || this.languageBusy()) return;
    this.languageBusy.set(true);
    this.languageMessage.set('');
    this.http.delete(`${this.languageBase}/${featureId}/${ruleId}`).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: () => {
        if (this.selectedFeatureId() !== featureId) return;
        this.languageRules.update(rules => rules.filter(rule => rule.id !== ruleId));
        this.loadLanguageRule(null);
        this.languageBusy.set(false);
        this.languageMessage.set('Règle supprimée.');
      },
      error: e => { if (this.selectedFeatureId() !== featureId) return; this.languageBusy.set(false); this.languageMessage.set(e.error?.detail ?? e.error?.message ?? 'Suppression impossible.'); },
    });
  }
  protected readonly languageMode = signal(false);
  protected get category() { return this.languageMode() ? 'LANGUAGE' : this.proficiencyType(); }
  protected changeCategory(type: string) {
    if ((type === 'LANGUAGE') !== this.languageMode()) {
      const label = this.label;
      const count = this.count;
      this.loadLanguageRule(null);
      this.loadProficiencyRule(null);
      this.languageMode.set(type === 'LANGUAGE');
      this.label = label;
      this.count = count;
    }
    this.languageMode.set(type === 'LANGUAGE');
    if (type !== 'LANGUAGE') this.setProficiencyType(type);
  }
  protected get ruleSelection(): string | null {
    return this.languageMode()
      ? (this.languageRuleId === null ? null : `language:${this.languageRuleId}`)
      : (this.proficiencyRuleId === null ? null : `proficiency:${this.proficiencyRuleId}`);
  }
  protected selectRule(value: string | null) {
    if (value === null) {
      this.loadLanguageRule(null);
      this.loadProficiencyRule(null);
      return;
    }
    const [kind, id] = value.split(':');
    this.languageMode.set(kind === 'language');
    if (kind === 'language') this.loadLanguageRule(Number(id));
    else this.loadProficiencyRule(Number(id));
  }
  protected get label() { return this.languageMode() ? this.languageLabel : this.proficiencyLabel; }
  protected set label(value: string) { if (this.languageMode()) this.languageLabel = value; else this.proficiencyLabel = value; }
  protected get count() { return this.languageMode() ? this.languageCount : this.proficiencyCount; }
  protected set count(value: number) { if (this.languageMode()) this.languageCount = value; else this.proficiencyCount = value; }
  protected get optionIds() { return this.languageMode() ? this.languageIds : this.proficiencyOptionIds; }
  protected get options() { return this.languageMode() ? this.languageOptions() : this.filteredProficiencies(); }
  protected toggleOption(id: number, checked: boolean) { if (this.languageMode()) this.toggleLanguage(id, checked); else this.toggleProficiency(id, checked); }
  protected saveRule() { if (this.languageMode()) this.saveLanguage(); else this.saveProficiency(() => this.closeRule()); }
  protected categoryLabel(type: string): string {
    return ({SKILL: 'Compétences', SAVING_THROW: 'Jets de sauvegarde', WEAPON: 'Armes', WEAPON_GROUP: 'Groupes d’armes', ARMOR: 'Armures', TOOL: 'Outils'} as Record<string, string>)[type] ?? type;
  }
  protected get contextReadOnly() { return this.editor().contextReadOnly; }
  protected get filteredProficiencies() { return this.editor().filteredProficiencies; }
  protected get loadProficiencyRule() { return this.editor().loadProficiencyRule.bind(this.editor()); }
  protected get proficiencyBusy() { return this.editor().proficiencyBusy; }
  protected get proficiencyCount() { return this.editor().proficiencyCount; }
  protected set proficiencyCount(value: EditorContext['proficiencyCount']) { this.editor().proficiencyCount = value; }
  protected get proficiencyFeatureId() { return this.editor().proficiencyFeatureId; }
  protected set proficiencyFeatureId(value: EditorContext['proficiencyFeatureId']) { this.editor().proficiencyFeatureId = value; }
  protected get proficiencyLabel() { return this.editor().proficiencyLabel; }
  protected set proficiencyLabel(value: EditorContext['proficiencyLabel']) { this.editor().proficiencyLabel = value; }
  protected get proficiencyMessage() { return this.editor().proficiencyMessage; }
  protected get proficiencyOptionIds() { return this.editor().proficiencyOptionIds; }
  protected set proficiencyOptionIds(value: EditorContext['proficiencyOptionIds']) { this.editor().proficiencyOptionIds = value; }
  protected get proficiencyRuleId() { return this.editor().proficiencyRuleId; }
  protected set proficiencyRuleId(value: EditorContext['proficiencyRuleId']) { this.editor().proficiencyRuleId = value; }
  protected get proficiencyRules() { return this.editor().proficiencyRules; }
  protected get proficiencyType() { return this.editor().proficiencyType; }
  protected get proficiencyTypes() { return this.editor().proficiencyTypes; }
  protected get saveProficiency() { return this.editor().saveProficiency.bind(this.editor()); }
  protected get selectedFeatureId() { return this.editor().selectedFeatureId; }
  protected get setProficiencyType() { return this.editor().setProficiencyType.bind(this.editor()); }
  protected get toggleProficiency() { return this.editor().toggleProficiency.bind(this.editor()); }
}
