import { CommonModule } from '@angular/common';
import { Component, computed, effect, input, output, signal, untracked } from '@angular/core';
import {
  StartingEquipmentConfiguration, StartingEquipmentEntry, StartingEquipmentGroup,
  StartingEquipmentPayload, StartingEquipmentPreview, StartingEquipmentRequirement, StartingTrinketChoice, StartingTrinketEntry, StartingTrinketMethod,
} from '@core/services/starting-equipment.model';
import {
  configurationView, emptyChoices, EquipmentSource, evaluateEquipmentDraft, formatStartingMoney, initialDraft, trinketMethods, resolveTrinketChoice,
} from './equipment-draft';

@Component({
  selector: 'app-character-builder-equipment',
  standalone: true,
  imports: [CommonModule],
  templateUrl: './character-builder-equipment.html',
  styleUrl: './character-builder-equipment.scss',
})
export class CharacterBuilderEquipment {
  readonly preview = input<StartingEquipmentPreview | null>(null);
  readonly hasBackground = input(false);
  readonly loading = input(false);
  readonly error = input<string | null>(null);
  readonly disabled = input(false);
  readonly changed = output<{ complete: boolean; payload: StartingEquipmentPayload | null }>();
  readonly retry = output<void>();

  protected readonly draft = signal(initialDraft(null, false));
  protected readonly result = computed(() => evaluateEquipmentDraft(this.preview(), this.draft(), this.hasBackground()));
  protected readonly sources: EquipmentSource[] = ['class', 'background'];
  protected readonly money = formatStartingMoney;

  constructor() {
    effect(() => {
      const preview = this.preview();
      const background = this.hasBackground();
      untracked(() => this.draft.set(initialDraft(preview, background)));
    });
    effect(() => {
      const result = this.result();
      this.changed.emit({ complete: result.complete, payload: result.payload });
    });
  }

  protected configurations(source: EquipmentSource): StartingEquipmentConfiguration[] {
    return (source === 'class' ? this.preview()?.classConfigurations : this.preview()?.backgroundConfigurations) ?? [];
  }

  protected selectedConfiguration(source: EquipmentSource): number | null {
    return source === 'class' ? this.draft().classId : this.draft().backgroundId;
  }

  protected view(source: EquipmentSource) {
    return configurationView(this.preview(), source, this.selectedConfiguration(source));
  }

  protected configLabel(config: StartingEquipmentConfiguration): string {
    if (config.scope === 'official') return 'Officiel · règles 2014';
    return (config.scope === 'campaign' ? 'Campagne' : 'Privé') + ' · ' + config.importKey;
  }

  protected setManual(manual: boolean): void {
    if (this.disabled()) return;
    this.draft.update(d => ({ ...d, manual, deferredManual: false }));
  }

  protected chooseConfiguration(source: EquipmentSource, raw: string): void {
    if (this.disabled()) return;
    const id = raw === '' ? null : Number(raw);
    if (id !== null && !(source === 'background' && id === 0)
      && !this.configurations(source).some(c => c.id === id && c.view !== null)) return;
    this.draft.update(d => source === 'class'
      ? { ...d, classId: id, classChoices: emptyChoices(), trinketChoices: {}, deferredManual: false }
      : { ...d, backgroundId: id, backgroundChoices: emptyChoices(), trinketChoices: {}, deferredManual: false });
  }

  protected chosen(source: EquipmentSource, group: StartingEquipmentGroup, key: string): boolean {
    return this.choices(source).groups[group.key]?.includes(key) ?? false;
  }

  protected optionCount(source: EquipmentSource, group: StartingEquipmentGroup): number {
    return this.choices(source).groups[group.key]?.length ?? 0;
  }

  protected chooseOption(source: EquipmentSource, group: StartingEquipmentGroup, key: string, checked: boolean): void {
    if (this.disabled() || !group.options.some(o => o.key === key && o.available)) return;
    const current = this.choices(source);
    const previous = current.groups[group.key] ?? [];
    let selected = checked ? [...new Set([...previous, key])] : previous.filter(k => k !== key);
    if (group.selectionCount === 1 && checked) selected = [key];
    if (selected.length > group.selectionCount) return;
    const entries = { ...current.entries };
    for (const option of group.options) {
      if (!selected.includes(option.key)) for (const entry of option.entries) delete entries[entry.path];
    }
    this.updateChoices(source, { groups: { ...current.groups, [group.key]: selected }, entries });
  }

  protected slots(entry: StartingEquipmentEntry): number[] {
    return Array.from({ length: entry.selectionCount ?? 0 }, (_, i) => i);
  }

  protected value(source: EquipmentSource, path: string, slot: number): number {
    return this.choices(source).entries[path]?.[slot] ?? 0;
  }

  protected candidateDisabled(source: EquipmentSource, entry: StartingEquipmentEntry, slot: number, itemId: number): boolean {
    return !entry.allowDuplicates && (this.choices(source).entries[entry.path] ?? []).some((id, i) => i !== slot && id === itemId);
  }

  protected chooseItem(source: EquipmentSource, entry: StartingEquipmentEntry, slot: number, raw: string): void {
    if (this.disabled() || !entry.available || slot < 0 || slot >= (entry.selectionCount ?? 0)) return;
    const id = raw === '' ? 0 : Number(raw);
    if (id !== 0 && (!entry.candidates?.some(item => item.itemId === id) || this.candidateDisabled(source, entry, slot, id))) return;
    const choices = this.choices(source);
    const values = Array.from({ length: entry.selectionCount ?? 0 }, (_, i) => choices.entries[entry.path]?.[i] ?? 0);
    values[slot] = id;
    this.updateChoices(source, { ...choices, entries: { ...choices.entries, [entry.path]: values } });
  }

  protected readonly methods = trinketMethods;
  protected readonly resolveTrinket = resolveTrinketChoice;

  protected trinketChoice(requirement: StartingEquipmentRequirement): StartingTrinketChoice | undefined {
    return requirement.grantId ? this.draft().trinketChoices[requirement.grantId] : undefined;
  }

  protected trinketSlots(requirement: StartingEquipmentRequirement): number[] {
    return Array.from({ length: requirement.selectionCount }, (_, index) => index);
  }

  protected range(entry: StartingTrinketEntry): string {
    return entry.from === entry.to ? String(entry.from) : entry.from + '–' + entry.to;
  }

  protected methodLabel(method: StartingTrinketMethod): string {
    return { choose: 'Choisir dans la table', roll: 'Saisir le résultat du dé', personal: 'Objet personnel' }[method];
  }

  protected setTrinketMethod(requirement: StartingEquipmentRequirement, method: string): void {
    const id = requirement.grantId;
    if (this.disabled() || !id) return;
    if (!method) {
      this.draft.update(d => {
        const trinketChoices = { ...d.trinketChoices };
        delete trinketChoices[id];
        return { ...d, trinketChoices, deferredManual: false };
      });
      return;
    }
    if (!trinketMethods(requirement).includes(method as StartingTrinketMethod)) return;
    if (method === 'choose') this.updateTrinket({ grantId: id, method, keys: this.trinketSlots(requirement).map(() => '') });
    else if (method === 'roll') this.updateTrinket({ grantId: id, method, rolls: this.trinketSlots(requirement).map(() => 0) });
    else if (method === 'personal') this.updateTrinket({ grantId: id, method, name: '', description: '' });
  }

  protected setTrinketKey(requirement: StartingEquipmentRequirement, slot: number, key: string): void {
    const choice = this.trinketChoice(requirement);
    if (choice?.method !== 'choose' || (key !== '' && !requirement.table?.entries.some(entry => entry.key === key))) return;
    const keys = [...choice.keys]; keys[slot] = key;
    this.updateTrinket({ ...choice, keys });
  }

  protected setTrinketRoll(requirement: StartingEquipmentRequirement, slot: number, value: string): void {
    const choice = this.trinketChoice(requirement);
    if (choice?.method !== 'roll') return;
    const rolls = [...choice.rolls]; rolls[slot] = Number(value) || 0;
    this.updateTrinket({ ...choice, rolls });
  }

  protected setPersonalTrinket(requirement: StartingEquipmentRequirement, field: 'name' | 'description', value: string): void {
    const choice = this.trinketChoice(requirement);
    if (choice?.method === 'personal') this.updateTrinket({ ...choice, [field]: value });
  }

  protected trinketEntryForRoll(requirement: StartingEquipmentRequirement, roll: number): StartingTrinketEntry | undefined {
    return Number.isInteger(roll) ? requirement.table?.entries.find(entry => roll >= entry.from && roll <= entry.to) : undefined;
  }

  private updateTrinket(choice: StartingTrinketChoice): void {
    if (!this.disabled()) this.draft.update(d => ({ ...d, trinketChoices: { ...d.trinketChoices, [choice.grantId]: choice }, deferredManual: false }));
  }

  protected confirmDeferred(confirmed: boolean): void {
    if (!this.disabled()) this.draft.update(d => ({ ...d, deferredManual: confirmed }));
  }

  protected requirementLabel(requirement: StartingEquipmentRequirement): string {
    const labels: Record<string, string> = {
      'feywild-trinkets': 'Babioles féeriques',
      'gothic-trinket': 'Babiole horrifique',
      evidence: 'Pièce à conviction ou babiole',
      'lucky-charm': 'Porte-bonheur',
      'pet-mouse': 'Souris de compagnie',
      inheritance: 'Héritage',
      'tribal-mark': 'Marque tribale ou tatouage',
    };
    return labels[requirement.key] ?? (requirement.kind === 'trinket' ? 'Babiole' : requirement.key);
  }

  private choices(source: EquipmentSource) {
    return source === 'class' ? this.draft().classChoices : this.draft().backgroundChoices;
  }

  private updateChoices(source: EquipmentSource, choices: ReturnType<typeof emptyChoices>): void {
    this.draft.update(d => source === 'class' ? { ...d, classChoices: choices } : { ...d, backgroundChoices: choices });
  }
}
