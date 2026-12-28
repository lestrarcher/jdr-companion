import { Component, DestroyRef, HostListener, inject, OnInit, signal } from '@angular/core';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';
import {
  filterTrinkets, firstUncovered, newTrinketEntry, tableProblem, toTrinketDraft, validDie,
  TrinketCatalogue, TrinketEntry, TrinketTable, TrinketTableDraft,
} from './starting-trinket-editor.model';

@Component({
  selector: 'app-starting-trinket-editor',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './starting-trinket-editor.html',
  styleUrl: './starting-trinket-editor.scss',
})
export class StartingTrinketEditor implements OnInit {
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly official = inject(REFERENCE_VIEW_ORIGIN) === 'OFFICIAL';
  protected readonly catalogue = signal<TrinketCatalogue | null>(null);
  protected readonly draft = signal<TrinketTableDraft | null>(null);
  protected readonly query = signal('');
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly message = signal('');
  private original = '';

  ngOnInit(): void { this.load(); }

  protected dirty(): boolean { return this.draft() !== null && JSON.stringify(this.draft()) !== this.original; }
  canDiscard(): boolean {
    if (this.busy()) return false;
    return !this.dirty() || window.confirm('Abandonner les modifications non enregistrées de la table de babioles ?');
  }
  @HostListener('window:beforeunload', ['$event'])
  protected beforeUnload(event: BeforeUnloadEvent): void {
    if (this.busy() || this.dirty()) event.preventDefault();
  }
  private url(): string { return `/api/reference/${this.official ? 'official' : 'custom'}/starting-trinkets/editor`; }

  private load(): void {
    if (this.busy()) return;
    this.busy.set(true);
    this.error.set('');
    const previousId = this.draft()?.id;
    this.http.get<TrinketCatalogue>(this.url()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: data => {
        this.catalogue.set(data);
        const selected = data.tables.find(table => table.id === previousId) ?? data.tables[0];
        this.open(selected ? toTrinketDraft(selected) : null);
        this.busy.set(false);
      },
      error: error => { this.error.set(this.errorMessage(error)); this.busy.set(false); },
    });
  }
  protected reload(): void { if (this.canDiscard()) this.load(); }
  protected selectTable(table: TrinketTable): void {
    if (this.draft()?.id !== table.id && this.canDiscard()) this.open(toTrinketDraft(table));
  }
  protected newTable(): void {
    if (!this.official && this.canDiscard()) this.open(toTrinketDraft());
  }
  private open(draft: TrinketTableDraft | null): void {
    this.draft.set(draft);
    this.original = JSON.stringify(draft);
    this.query.set('');
    this.error.set('');
    this.message.set('');
  }

  protected campaignName(id: number | null): string {
    if (id === null) return 'Toutes mes campagnes';
    return this.catalogue()?.campaigns.find(campaign => campaign.id === id)?.name ?? 'Campagne indisponible';
  }

  protected usage(draft: TrinketTableDraft): number {
    return this.catalogue()?.tables.find(table => table.id === draft.id)?.usageCount ?? 0;
  }
  protected problem(draft: TrinketTableDraft): string | null { return tableProblem(draft, this.usage(draft)); }
  protected gap(draft: TrinketTableDraft): number | null { return firstUncovered(draft); }
  protected canGenerate(draft: TrinketTableDraft): boolean { return draft.entries.length === 0 && validDie(draft.dieSides); }
  protected visibleRows(draft: TrinketTableDraft): TrinketEntry[] { return filterTrinkets(draft, this.query()); }
  protected range(entry: TrinketEntry): string { return entry.from === entry.to ? String(entry.from) : `${entry.from}–${entry.to}`; }

  protected addEntry(draft: TrinketTableDraft): void {
    const next = this.gap(draft);
    if (this.official || this.busy() || next === null) return;
    draft.entries.push(newTrinketEntry(next));
    this.query.set('');
  }
  protected generateEntries(draft: TrinketTableDraft): void {
    if (this.official || this.busy() || !this.canGenerate(draft)) return;
    draft.entries = Array.from({ length: draft.dieSides }, (_, i) => newTrinketEntry(i + 1));
    this.query.set('');
  }
  protected removeEntry(draft: TrinketTableDraft, entry: TrinketEntry): void {
    if (this.official || this.busy()) return;
    const index = draft.entries.findIndex(row => row.key === entry.key);
    if (index >= 0) draft.entries.splice(index, 1);
  }

  protected save(): void {
    const draft = this.draft();
    if (this.official || this.busy() || !draft || !this.dirty() || this.problem(draft)) return;
    if (this.usage(draft) > 0 && !window.confirm('Cette table est utilisée par des règles d’équipement. Les futurs personnages utiliseront son nouveau contenu. Continuer ?')) return;
    this.busy.set(true);
    this.error.set('');
    this.message.set('');
    this.http.put<{ table: TrinketTable }>(this.url(), draft).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: ({ table }) => {
        const catalogue = this.catalogue()!;
        const tables = [...catalogue.tables.filter(row => row.id !== table.id), table]
          .sort((a, b) => a.name.localeCompare(b.name, 'fr'));
        this.catalogue.set({ ...catalogue, tables });
        this.open(toTrinketDraft(table));
        this.message.set(table.ready ? 'Table enregistrée et disponible dans l’éditeur d’équipement.' : 'Brouillon enregistré.');
        this.busy.set(false);
      },
      error: error => { this.error.set(this.errorMessage(error)); this.busy.set(false); },
    });
  }

  protected delete(): void {
    const draft = this.draft();
    if (this.official || this.busy() || !draft?.id || this.usage(draft) > 0) return;
    if (!window.confirm('Supprimer cette table personnalisée ?')) return;
    this.busy.set(true);
    this.error.set('');
    this.message.set('');
    this.http.delete(this.url(), { body: { id: draft.id, revision: draft.revision } }).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: () => {
        const catalogue = this.catalogue()!;
        const tables = catalogue.tables.filter(table => table.id !== draft.id);
        this.catalogue.set({ ...catalogue, tables });
        this.open(tables[0] ? toTrinketDraft(tables[0]) : null);
        this.message.set('Table supprimée.');
        this.busy.set(false);
      },
      error: error => { this.error.set(this.errorMessage(error)); this.busy.set(false); },
    });
  }

  private errorMessage(error: HttpErrorResponse): string {
    return typeof error.error?.message === 'string' ? error.error.message : 'La table de babioles n’a pas pu être chargée ou enregistrée.';
  }
}
