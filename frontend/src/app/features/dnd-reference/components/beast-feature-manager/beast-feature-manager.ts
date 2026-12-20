import { Component, inject, signal, computed, OnInit, input } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { REFERENCE_EDITOR_SCOPE, REFERENCE_READ_ONLY, REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';
import { BeastProfileEditor, BeastProfile } from './beast-profile-editor';
import { CREATURE_TYPES, CreatureType, creatureTypeLabel } from './creature-types';

type Beast = { id: number; name: string; slug: string; imageFilename: string | null; creatureType: CreatureType; creatureSubtypes: string[]; familiarEligibility?: string; spiritTemplate?: boolean };
type Feature = { id: number; name: string; description: string | null };
type Link = { beastId: number; featureId: number };

@Component({
  selector: 'app-beast-feature-manager',
  standalone: true,
  imports: [FormsModule, BeastProfileEditor],
  templateUrl: './beast-feature-manager.html',
  styleUrl: './beast-feature-manager.scss',
})
export class BeastFeatureManager implements OnInit {
  readonly mode = input<'catalog' | 'assignments'>('catalog');
  private readonly http = inject(HttpClient);
  protected readonly readOnly = inject(REFERENCE_READ_ONLY);
  protected readonly beastScope = inject(REFERENCE_VIEW_ORIGIN) === 'OFFICIAL' ? 'official' : inject(REFERENCE_EDITOR_SCOPE);
  protected readonly beasts = signal<Beast[]>([]);
  protected readonly features = signal<Feature[]>([]);
  protected readonly links = signal<Link[]>([]);
  protected readonly selectedBeast = signal<number | null>(null);
  protected readonly creating = signal(false);
  protected readonly activeTab = signal<'stats' | 'weapons' | 'traits'>('stats');
  protected readonly tabs = [{id:'stats',label:'Stats'}, {id:'weapons',label:'Armes'}, {id:'traits',label:'Traits'}] as const;
  protected readonly selectedFeatures = signal<number[]>([]);
  protected readonly imageBusy = signal(false);
  protected readonly selectedImageUrl = computed(() => {
    const filename = this.beasts().find(b => b.id === this.selectedBeast())?.imageFilename;
    return filename ? `/api/public/beasts/images/${filename}/thumbnail` : null;
  });
  protected readonly message = signal('');
  protected readonly filter = signal('');
  protected readonly creatureTypes = CREATURE_TYPES;
  protected readonly typeLabel = creatureTypeLabel;
  protected readonly typeFilter = signal<CreatureType | 'all'>('all');
  protected readonly filteredBeasts = computed(() => {
    const search = this.filter().trim().toLocaleLowerCase('fr');
    return this.beasts().filter(b =>
      (this.typeFilter() === 'all' || b.creatureType === this.typeFilter())
      && [b.name, b.slug, ...b.creatureSubtypes,
        b.spiritTemplate ? 'esprit évolutif invocation' : '',
        b.familiarEligibility === 'chain' ? 'familier pacte de la chaîne' : b.familiarEligibility === 'standard' ? 'familier' : '',
      ].some(value => value.toLocaleLowerCase('fr').includes(search)));
  });
  protected readonly selectedBeastName = computed(() => this.beasts().find(b => b.id === this.selectedBeast())?.name ?? '');
  protected readonly assignedFeatures = computed(() => this.features().filter(f => this.selectedFeatures().includes(f.id)));

  ngOnInit(): void {
    this.http.get<{beasts: Beast[]; features: Feature[]; links: Link[]}>(`/api/dnd/beast-features/scope/${this.beastScope}`).subscribe({
      next: result => {
        this.beasts.set((result.beasts ?? []).map(b => ({...b, id: Number(b.id), name: b.name ?? b.slug, creatureType: b.creatureType ?? 'beast', creatureSubtypes: b.creatureSubtypes ?? []})));
        this.features.set((result.features ?? []).map(f => ({...f, id: Number(f.id)})));
        this.links.set((result.links ?? []).map(l => ({beastId: Number(l.beastId), featureId: Number(l.featureId)})));
        if (result.beasts?.length) this.selectBeast(Number(result.beasts[0].id));
      },
      error: () => this.message.set('Impossible de charger le bestiaire (droits administrateur requis).'),
    });
  }

  protected selectBeast(id: number): void {
    if (this.selectedBeast() !== id) this.activeTab.set('stats');
    this.creating.set(false);
    this.selectedBeast.set(id);
    this.selectedFeatures.set(this.links().filter(l => Number(l.beastId) === id).map(l => Number(l.featureId)));
    this.message.set('');
  }

  protected newBeast(): void {
    this.activeTab.set('stats');
    this.creating.set(true); this.selectedBeast.set(null); this.selectedFeatures.set([]); this.message.set('');
  }
  protected profileSaved(beast: BeastProfile): void {
    if (!beast.id) return;
    const entry = {id: beast.id, name: beast.name ?? beast.slug, slug: beast.slug, imageFilename: beast.imageFilename ?? null, creatureType: beast.creatureType ?? 'beast', creatureSubtypes: beast.creatureSubtypes ?? [], familiarEligibility: beast.familiarEligibility ?? 'none', spiritTemplate: !!beast.spiritScaling};
    this.beasts.update(items => [...items.filter(b => b.id !== beast.id), entry].sort((a,b) => a.name.localeCompare(b.name, 'fr')));
    this.selectBeast(beast.id);
  }
  protected profileDeleted(id: number): void {
    this.beasts.update(items => items.filter(b => b.id !== id));
    this.links.update(items => items.filter(l => l.beastId !== id));
    const first = this.beasts()[0];
    if (first) this.selectBeast(first.id); else this.selectedBeast.set(null);
  }

  protected uploadImage(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    const id = this.selectedBeast();
    if (!file || id === null || this.readOnly || this.imageBusy()) return;
    if (!['image/jpeg', 'image/png', 'image/webp', 'image/gif'].includes(file.type) || file.size > 5 * 1024 * 1024) {
      this.message.set('Image JPEG, PNG, WebP ou GIF de 5 Mo maximum.'); input.value = ''; return;
    }
    const data = new FormData(); data.append('image', file);
    this.imageBusy.set(true);
    this.http.post<{imageUrl: string}>(`/api/dnd/beast-features/${id}/image`, data).subscribe({
      next: result => {
        const filename = result.imageUrl.split('/').pop() ?? null;
        this.beasts.update(items => items.map(b => b.id === id ? {...b, imageFilename: filename} : b));
        this.imageBusy.set(false); this.message.set('Illustration enregistrée.'); input.value = '';
      },
      error: e => { this.imageBusy.set(false); this.message.set(e.error?.detail ?? 'Upload impossible.'); input.value = ''; },
    });
  }

  protected deleteImage(): void {
    const id = this.selectedBeast();
    if (id === null || this.readOnly || this.imageBusy()) return;
    this.imageBusy.set(true);
    this.http.delete(`/api/dnd/beast-features/${id}/image`).subscribe({
      next: () => { this.beasts.update(items => items.map(b => b.id === id ? {...b, imageFilename: null} : b)); this.imageBusy.set(false); this.message.set('Illustration supprimée.'); },
      error: () => { this.imageBusy.set(false); this.message.set('Suppression impossible.'); },
    });
  }

}
