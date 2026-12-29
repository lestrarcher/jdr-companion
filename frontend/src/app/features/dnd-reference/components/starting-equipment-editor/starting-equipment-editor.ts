import { Component, computed, DestroyRef, HostListener, inject, OnInit, signal } from '@angular/core';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { FormsModule, NgModel } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { REFERENCE_VIEW_ORIGIN, REFERENCE_READ_ONLY } from '@core/services/reference-editor-context';
import { ReferencePicker } from '../reference-picker/reference-picker';
import { StartingEquipmentEntries } from './starting-equipment-entries';
import {
  EquipmentConfiguration, EquipmentDraft, EquipmentEditorCatalogue, EquipmentGroup,
  SourceType, TrinketMode, TrinketRule, newGroup, newOption, newTrinket, toDraft,
} from './starting-equipment-editor.model';

@Component({
  selector: 'app-starting-equipment-editor',
  standalone: true,
  imports: [FormsModule, ReferencePicker, StartingEquipmentEntries],
  templateUrl: './starting-equipment-editor.html',
  styleUrl: './starting-equipment-editor.scss',
})
export class StartingEquipmentEditor implements OnInit {
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly official = inject(REFERENCE_VIEW_ORIGIN) === 'OFFICIAL';
  protected readonly readOnly = inject(REFERENCE_READ_ONLY, { optional: true }) ?? this.official;
  protected readonly editing = signal(false);
  protected readonly search = signal('');
  protected readonly configuredOnly = signal(false);
  protected readonly catalogue = signal<EquipmentEditorCatalogue | null>(null);
  protected readonly campaignId = signal<number | null>(null);
  protected readonly sourceType = signal<SourceType>('class');
  protected readonly sourceId = signal<number | null>(null);
  protected readonly draft = signal<EquipmentDraft | null>(null);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly message = signal('');
  private original = '';
  protected readonly allSources = computed(() => (this.catalogue()?.sources ?? [])
    .filter(source => source.type === this.sourceType())
    .sort((a, b) => a.name.localeCompare(b.name, 'fr')));
  protected readonly selectedSource = computed(() => this.allSources().find(source => source.id === this.sourceId()));
  protected readonly configurations = computed(() => new Map((this.catalogue()?.configurations ?? [])
    .filter(config => config.sourceType === this.sourceType()).map(config => [config.sourceId, config])));
  protected readonly sourceOptions = computed(() => {
    const normalize = (value: string) => value.toLocaleLowerCase('fr').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    const query = normalize(this.search().trim());
    return this.allSources().filter(source => normalize(source.name).includes(query)
      && (!this.configuredOnly() || this.configurations().has(source.id)));
  });
  protected readonly tableOptions = computed(() => (this.catalogue()?.tables ?? [])
    .filter(table => table.ready)
    .map(table => ({ ...table, name: table.name + ' · d' + table.dieSides })));
  protected readonly trinketModes: { value: TrinketMode; label: string }[] = [
    { value: 'choose-or-roll', label: 'Choix ou tirage' }, { value: 'choose', label: 'Choix' },
    { value: 'roll', label: 'Tirage' }, { value: 'choose-personal-or-roll', label: 'Objet personnel ou tirage' },
  ];

  ngOnInit(): void { this.load(); }

  protected dirty(): boolean { return this.draft() !== null && JSON.stringify(this.draft()) !== this.original; }
  canDiscard(): boolean {
    if (this.busy()) return false;
    return !this.dirty() || window.confirm('Abandonner les modifications non enregistrées de l’équipement de départ ?');
  }
  @HostListener('window:beforeunload', ['$event'])
  protected beforeUnload(event: BeforeUnloadEvent): void {
    if (this.dirty() || this.busy()) event.preventDefault();
  }
  private url(): string { return `/api/reference/${this.official ? 'official' : 'custom'}/starting-equipment/editor`; }
  private params(): Record<string, string> {
    const id = this.campaignId();
    return id === null ? {} : { campaignId: String(id) };
  }
  protected load(): void {
    if (this.busy()) return;
    this.busy.set(true);
    this.error.set('');
    this.http.get<EquipmentEditorCatalogue>(this.url(), { params: this.params() })
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: catalogue => {
          this.catalogue.set(catalogue);
          const id = this.sourceId();
          if (id !== null && !catalogue.sources.some(source => source.type === this.sourceType() && source.id === id)) this.sourceId.set(null);
          this.openDraft();
          this.busy.set(false);
        },
        error: error => { this.catalogue.set(null); this.draft.set(null); this.busy.set(false); this.error.set(this.errorMessage(error)); },
      });
  }
  protected reload(): void { if (this.canDiscard()) { this.message.set(''); this.load(); } }
  protected changeCampaign(id: number | null, model: NgModel): void {
    if (id === this.campaignId()) return;
    if (!this.canDiscard()) { model.control.setValue(this.campaignId(), { emitEvent: false, emitViewToModelChange: false }); return; }
    this.campaignId.set(id);
    this.message.set('');
    this.load();
  }
  protected changeSourceType(type: SourceType, model: NgModel): void {
    if (type === this.sourceType()) return;
    if (!this.canDiscard()) { model.control.setValue(this.sourceType(), { emitEvent: false, emitViewToModelChange: false }); return; }
    this.sourceType.set(type);
    this.search.set('');
    this.sourceId.set(null);
    this.openDraft();
  }
  protected selectSource(id: number): void {
    if (id === this.sourceId() || !this.canDiscard()) return;
    this.sourceId.set(id);
    this.openDraft();
  }
  private openDraft(): void {
    const id = this.sourceId();
    const configuration = this.configurations().get(id ?? -1);
    const draft = id === null || !configuration ? null : toDraft(this.sourceType(), id, configuration);
    this.draft.set(draft);
    this.original = JSON.stringify(draft);
    this.editing.set(false);
    this.error.set('');
    this.message.set('');
  }
  protected startEditing(): void {
    const id = this.sourceId();
    if (this.readOnly || this.busy() || id === null) return;
    const draft = toDraft(this.sourceType(), id, this.configurations().get(id));
    this.draft.set(draft);
    this.original = JSON.stringify(draft);
    this.editing.set(true);
    this.message.set('');
    this.error.set('');
  }
  protected cancelEditing(): void { if (this.canDiscard()) this.openDraft(); }
  protected modeName(mode: TrinketMode): string {
    return this.trinketModes.find(row => row.value === mode)?.label ?? mode;
  }
  protected addGroup(draft: EquipmentDraft): void { draft.groups.push(newGroup()); }
  protected addOption(group: EquipmentGroup): void { group.options.push(newOption()); }
  protected addTrinket(draft: EquipmentDraft): void { draft.trinkets.push(newTrinket()); }
  protected remove<T>(rows: T[], index: number): void { rows.splice(index, 1); }
  protected move<T>(rows: T[], index: number, delta: number): void {
    const target = index + delta;
    if (target >= 0 && target < rows.length) [rows[index], rows[target]] = [rows[target], rows[index]];
  }
  protected changeMode(rule: TrinketRule, mode: TrinketMode): void {
    rule.mode = mode;
    if (mode === 'choose-personal-or-roll') { rule.selectionCount = 1; rule.allowDuplicates = false; }
  }
  protected tableName(id: number | null): string {
    return this.catalogue()?.tables.find(table => table.id === id)?.name ?? 'Table indisponible';
  }

  protected save(): void {
    const draft = this.draft();
    if (this.readOnly || !this.editing() || this.busy() || !draft) return;
    if (!draft.entries.length && !draft.groups.length) {
      this.error.set('Ajoute au moins un équipement fixe ou un groupe de choix.');
      return;
    }
    if (this.official && !window.confirm('Enregistrer cette configuration officielle pour les futures créations de personnages ?')) return;
    this.busy.set(true);
    this.message.set('');
    this.error.set('');
    this.http.put<{ configuration: EquipmentConfiguration }>(this.url(), draft, { params: this.params() })
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: ({ configuration }) => {
          const catalogue = this.catalogue()!;
          this.catalogue.set({ ...catalogue, configurations: [
            ...catalogue.configurations.filter(config => config.sourceType !== configuration.sourceType || config.sourceId !== configuration.sourceId), configuration,
          ] });
          this.openDraft();
          this.message.set('Configuration enregistrée.');
          this.busy.set(false);
        },
        error: error => { this.error.set(this.errorMessage(error)); this.busy.set(false); },
      });
  }

  protected delete(): void {
    const draft = this.draft();
    if (this.official || this.readOnly || this.busy() || !draft?.revision || !window.confirm('Supprimer cette configuration personnalisée ? Les personnages existants ne seront pas modifiés.')) return;
    this.busy.set(true);
    this.message.set('');
    this.error.set('');
    const { sourceType, sourceId, revision } = draft;
    this.http.delete(this.url(), { params: this.params(), body: { sourceType, sourceId, revision } })
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: () => {
          const catalogue = this.catalogue()!;
          this.catalogue.set({ ...catalogue, configurations: catalogue.configurations.filter(config => config.sourceType !== sourceType || config.sourceId !== sourceId) });
          this.openDraft();
          this.message.set('Configuration supprimée.');
          this.busy.set(false);
        },
        error: error => { this.error.set(this.errorMessage(error)); this.busy.set(false); },
      });
  }

  private errorMessage(error: HttpErrorResponse): string {
    return typeof error.error?.message === 'string' ? error.error.message : 'Le référentiel n’a pas pu être enregistré ou chargé.';
  }
}
