import { Component, computed, input } from '@angular/core';
import { FormsModule, NgModel } from '@angular/forms';
import { ReferencePicker } from '../reference-picker/reference-picker';
import { EquipmentEntry, EquipmentItem, EquipmentPack, EntryType, newEntry } from './starting-equipment-editor.model';

@Component({
  selector: 'app-starting-equipment-entries',
  standalone: true,
  imports: [FormsModule, ReferencePicker],
  templateUrl: './starting-equipment-entries.html',
  styleUrl: './starting-equipment-editor.scss',
})
export class StartingEquipmentEntries {
  readonly entries = input.required<EquipmentEntry[]>();
  readonly items = input.required<EquipmentItem[]>();
  readonly packs = input.required<EquipmentPack[]>();
  readonly readOnly = input(false);
  protected readonly entryTypes: { value: EntryType; label: string }[] = [
    { value: 'item', label: 'Objet fixe' }, { value: 'pack', label: 'Sac / pack' },
    { value: 'currency', label: 'Monnaie' }, { value: 'item-choice', label: 'Liste d’objets au choix' },
    { value: 'catalogue-choice', label: 'Choix dans le catalogue' },
  ];
  protected readonly categories = [
    ['weapon', 'Armes'], ['armor', 'Armures'], ['shield', 'Boucliers'], ['gear', 'Matériel et outils'],
    ['potion', 'Potions'], ['scroll', 'Parchemins'], ['spellbook', 'Grimoires'], ['other', 'Autres'],
  ];
  protected readonly itemOptions = computed(() => this.items().map(item => ({
    ...item, name: item.name + (item.englishName ? ' · ' + item.englishName : '') + ' #' + item.id,
  })));
  protected readonly packOptions = computed(() => this.packs().map(pack => ({
    ...pack, name: pack.name + ' · ' + pack.items.length + ' références',
  })));
  protected add(): void { if (!this.readOnly()) this.entries().push(newEntry()); }
  protected remove(index: number): void { if (!this.readOnly()) this.entries().splice(index, 1); }
  protected move(index: number, delta: number): void {
    const rows = this.entries(), target = index + delta;
    if (!this.readOnly() && target >= 0 && target < rows.length) [rows[index], rows[target]] = [rows[target], rows[index]];
  }
  protected changeType(index: number, type: EntryType): void {
    if (!this.readOnly() && this.entryTypes.some(option => option.value === type)) {
      this.entries()[index] = newEntry(type, this.entries()[index].key);
    }
  }
  protected addCandidate(entry: Extract<EquipmentEntry, { type: 'item-choice' }>, id: number | null, model: NgModel): void {
    if (!this.readOnly() && id !== null && !entry.candidateIds.includes(id)) entry.candidateIds.push(id);
    model.control.setValue(null, { emitEvent: false, emitViewToModelChange: false });
  }
  protected removeCandidate(entry: Extract<EquipmentEntry, { type: 'item-choice' }>, index: number): void {
    if (!this.readOnly()) entry.candidateIds.splice(index, 1);
  }
  protected itemName(id: number | null): string {
    return this.itemOptions().find(item => item.id === id)?.name ?? (id === null ? 'Aucun objet' : 'Objet indisponible #' + id);
  }
  protected itemLabel(id: number | null): string {
    return this.items().find(item => item.id === id)?.name ?? (id === null ? 'Aucun objet' : 'Objet indisponible #' + id);
  }
  protected money(copper: number): string {
    return [Math.floor(copper / 100) ? Math.floor(copper / 100) + ' po' : '', Math.floor(copper % 100 / 10) ? Math.floor(copper % 100 / 10) + ' pa' : '', copper % 10 ? copper % 10 + ' pc' : ''].filter(Boolean).join(' ') || '0 pc';
  }
  protected criteriaLabel(entry: Extract<EquipmentEntry, { type: 'catalogue-choice' }>): string {
    return [
      this.categories.find(category => category[0] === entry.category)?.[1] ?? entry.category,
      entry.magical === null ? null : entry.magical ? 'magique' : 'non magique',
      entry.weaponGroup === 'simple-weapons' ? 'courantes' : entry.weaponGroup === 'martial-weapons' ? 'de guerre' : null,
      entry.weaponMode === 'melee' ? 'mêlée' : entry.weaponMode === 'ranged' ? 'distance' : null,
      entry.armorType === 'light' ? 'légère' : entry.armorType === 'medium' ? 'intermédiaire' : entry.armorType === 'heavy' ? 'lourde' : null,
    ].filter(Boolean).join(' · ');
  }
  protected packName(id: number | null): string {
    return this.packs().find(pack => pack.id === id)?.name ?? (id === null ? 'Aucun pack' : 'Pack indisponible #' + id);
  }
  protected packItems(id: number | null) { return this.packs().find(pack => pack.id === id)?.items ?? []; }
  protected categoryChanged(entry: Extract<EquipmentEntry, { type: 'catalogue-choice' }>, category: string): void {
    entry.category = category;
    entry.weaponGroup = null;
    entry.weaponMode = null;
    entry.armorType = null;
  }
}
