import { Component, inject, input, output, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { ItemConfiguration, itemEndpoint } from '../../item-configuration';
@Component({selector: 'app-item-equipment', standalone: true, imports: [FormsModule], templateUrl: './item-equipment.html', styleUrl: './item-equipment.scss'})
export class ItemEquipment {
  private readonly http = inject(HttpClient);
  readonly item = input.required<ItemConfiguration>();
  readonly saved = output<ItemConfiguration>();
  protected readonly labels: Record<string,string> = {free:'Libre',hand:'Main',armor:'Armure',one:'Une main',two:'Deux mains',versatile:'Polyvalent',individual:'Individuelle',stackable:'Empilable',legacy:'Historique',none:'Aucune',manual:'Manuelle','short-rest':'Repos court','long-rest':'Repos long',daily:'À l’aube'};
  protected draft: ItemConfiguration | null = null;
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected begin(dialog: HTMLDialogElement): void { this.draft = {...this.item()}; this.error.set(''); dialog.showModal(); }
  protected normalize(d: ItemConfiguration): void { if (!d.equippable) d.equipmentSlot = 'free'; d.handUsage = d.equipmentSlot === 'hand' ? d.handUsage ?? 'one' : null; }
  protected save(dialog: HTMLDialogElement): void {
    const d = this.draft;
    if (!d || this.busy()) return;
    this.normalize(d);
    this.busy.set(true); this.error.set('');
    this.http.put<ItemConfiguration>(`${itemEndpoint(d)}/equipment`, {equippable: d.equippable, equipmentSlot: d.equipmentSlot, handUsage: d.handUsage, requiresAttunement: d.requiresAttunement}).subscribe({
      next: result => { this.saved.emit(result); this.busy.set(false); dialog.close(); this.draft = null; },
      error: err => { this.busy.set(false); this.error.set(typeof err.error?.message === 'string' ? err.error.message : 'Enregistrement impossible.'); },
    });
  }
}
