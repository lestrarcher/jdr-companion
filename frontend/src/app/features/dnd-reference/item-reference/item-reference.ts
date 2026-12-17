import { ItemRollModifiers } from './components/item-roll-modifiers/item-roll-modifiers';
import type { RollModifierDefinition, RollModifierScopes } from '@core/services/legacy-character-feature-api.service';
import { ItemSpellbook } from './components/item-spellbook/item-spellbook';
import { Component, computed, inject, signal, input, OnInit } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';

import { ItemAffinities } from './components/item-affinities/item-affinities';
import { ItemDamageAffinity } from '../../../core/services/magic-item-api.service';

import { ItemSpells } from './components/item-spells/item-spells';
import { MagicItemSpellGrantResponse } from '../../../core/services/magic-item-api.service';
import { ItemConfiguration } from './item-configuration';
import { ItemEquipment } from './components/item-equipment/item-equipment';
import { ItemCharges } from './components/item-charges/item-charges';

interface Item extends ItemConfiguration {
  id: number; name: string; englishName: string | null; description: string | null;
  spellGrants?: MagicItemSpellGrantResponse[];
  damageAffinities?: ItemDamageAffinity[];
  rollModifiers?: RollModifierDefinition[];
  category: string; rarity: string | null; priceCopper: number | null; weightGrams: number | null;
}
@Component({
  selector: 'app-item-reference', standalone: true,
  imports: [CommonModule, FormsModule, ItemAffinities, ItemEquipment, ItemCharges, ItemSpells, ItemSpellbook, ItemRollModifiers],
  templateUrl: './item-reference.html', styleUrl: './item-reference.scss',
})
export class ItemReference implements OnInit {
  readonly official = input(true);
  readonly campaigns = signal<{id:number; name:string}[]>([]);
  readonly campaignFilter = signal<number | null>(null);
  readonly creating = signal(false);
  readonly saving = signal(false);
  readonly formError = signal('');
  draft = {name: '', description: '', rarity: 'common', campaignId: null as number | null, category: 'other'};
  beginCreate(): void { this.selected.set(null); this.creating.set(true); this.formError.set(''); this.draft = {name: '', description: '', rarity: 'common', campaignId: this.campaignFilter(), category: 'other'}; }
  saveInformation(): void {
    const d = this.draft; if (!d.campaignId || !d.name.trim() || this.saving()) return;
    this.saving.set(true); this.formError.set('');
    const base = `/api/campaigns/${d.campaignId}/magic-items`;
    const payload = {name:d.name, description:d.description, rarity:d.rarity};
    const selected = this.selected();
    const request = this.creating() ? this.http.post<unknown>(base, {...payload, category:d.category}) : this.http.put<unknown>(`${base}/${selected?.id}/information`, payload);
    request.subscribe({next: () => {this.saving.set(false); this.creating.set(false); this.selected.set(null); this.load();}, error: e => {this.saving.set(false); this.formError.set(e.error?.message ?? 'Enregistrement impossible.');}});
  }
  private readonly http = inject(HttpClient);
  readonly items = signal<Item[]>([]);
  readonly rollModifierScopes = signal<RollModifierScopes>({skills: [], abilities: []});
  readonly loading = signal(true);
  readonly error = signal('');
  readonly query = signal('');
  readonly rarity = signal('all');
  readonly selected = signal<Item | null>(null);
  readonly tabs = ['Informations', 'Équipement', 'Charges', 'Sorts', 'Armes', 'Armure', 'Bonus', 'Affinités'] as const;
  readonly tab = signal<string>('Informations');
  select(item: Item): void { this.creating.set(false); this.formError.set(''); this.selected.set(item); this.draft = {name:item.name, description:item.description ?? '', rarity:item.rarity ?? 'common', campaignId:item.campaignId ?? null, category:item.category}; this.tab.set('Informations'); }
  updateConfiguration(result: ItemConfiguration): void {
    this.items.update(items => items.map(item => item.id === result.id ? {...item, ...result} : item));
    const selected = this.selected();
    if (selected?.id === result.id) this.selected.set({...selected, ...result});
  }
  updateSpells(result: {id: number; spellGrants: MagicItemSpellGrantResponse[]}): void {
    this.items.update(items => items.map(item => item.id === result.id ? {...item, spellGrants: result.spellGrants} : item));
    const selected = this.selected();
    if (selected?.id === result.id) this.selected.set({...selected, spellGrants: result.spellGrants});
  }
  updateAffinities(result: {id: number; damageAffinities: ItemDamageAffinity[]}): void {
    this.items.update(items => items.map(item => item.id === result.id ? {...item, damageAffinities: result.damageAffinities} : item));
    const selected = this.selected();
    if (selected?.id === result.id) this.selected.set({...selected, damageAffinities: result.damageAffinities});
  }
  updateRollModifiers(result: {id: number; rollModifiers: RollModifierDefinition[]}): void {
    this.items.update(items => items.map(item => item.id === result.id ? {...item, rollModifiers: result.rollModifiers} : item));
    const selected = this.selected();
    if (selected?.id === result.id) this.selected.set({...selected, rollModifiers: result.rollModifiers});
  }
  readonly filtered = computed(() => {
    const q = this.query().trim().toLocaleLowerCase();
    return this.items().filter(item =>
      (this.campaignFilter() === null || item.campaignId === this.campaignFilter()) &&
      (this.rarity() === 'all' || (this.rarity() === 'none' ? item.rarity === null : item.rarity === this.rarity())) &&
      (!q || `${item.name} ${item.englishName ?? ''}`.toLocaleLowerCase().includes(q)));
  });
  ngOnInit(): void {
    if (!this.official()) this.http.get<{campaigns:{id:number;name:string}[]}>('/api/campaigns').subscribe({next:r=>this.campaigns.set(r.campaigns),error:()=>this.formError.set('Impossible de charger les campagnes.')});
    this.load();
  }
  private load(): void {
    this.loading.set(true); this.error.set('');
    this.http.get<{items: Item[]; rollModifierScopes?: RollModifierScopes}>(this.official() ? '/api/dnd/items' : '/api/dnd/custom-items').subscribe({
      next: res => { this.items.set(res.items); this.rollModifierScopes.set(res.rollModifierScopes ?? {skills: [], abilities: []}); this.loading.set(false); },
      error: () => { this.error.set('Impossible de charger le référentiel.'); this.loading.set(false); },
    });
  }
  campaignName(id?: number | null): string { return this.campaigns().find(c => c.id === id)?.name ?? 'Sans campagne'; }
  rarityLabel(value: string | null): string { return ({common:'Commun', uncommon:'Peu commun', rare:'Rare', 'very-rare':'Très rare', legendary:'Légendaire', artifact:'Artefact'} as Record<string,string>)[value ?? ''] ?? value ?? 'Sans rareté'; }
  categoryLabel(value: string): string { return ({gear:'Équipement', weapon:'Arme', armor:'Armure', shield:'Bouclier', potion:'Potion', scroll:'Parchemin', spellbook:'Grimoire', other:'Autre'} as Record<string,string>)[value] ?? value; }
  price(item: Item): string {
    if (item.priceCopper === null) return '—';
    const c = item.priceCopper;
    return c >= 100 && c % 100 === 0 ? `${c / 100} po` : c >= 10 && c % 10 === 0 ? `${c / 10} pa` : `${c} pc`;
  }
  weight(item: Item): string {
    if (item.weightGrams === null) return '—';
    return item.weightGrams >= 1000 ? `${(item.weightGrams / 1000).toLocaleString('fr-FR')} kg` : `${item.weightGrams} g`;
  }
}
