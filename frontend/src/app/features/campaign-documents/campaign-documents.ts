import { Component, inject, signal, DestroyRef, computed, HostListener } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { finalize, map } from 'rxjs';
import type { Observable } from 'rxjs';
import { CampaignDocumentApiService } from '@core/services/campaign-document-api.service';
import { MarkdownHelp, renderDocumentMarkdown } from '@core/components/document-markdown';
import { CharacterApiService } from '@core/services/character-api.service';
import type { CharacterDocumentType } from '@core/models/character-document.model';
import type { CampaignDocumentDetail, CampaignDocumentSummary, DocumentAssignment } from '@core/models/campaign-document.model';

@Component({
  selector: 'app-campaign-documents',
  imports: [RouterLink, MarkdownHelp],
  templateUrl: './campaign-documents.html',
  styleUrl: './campaign-documents.scss',
})
export class CampaignDocuments {
  private readonly route = inject(ActivatedRoute);
  private readonly api = inject(CampaignDocumentApiService);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly campaignId = Number(this.route.snapshot.paramMap.get('campaignId'));
  protected readonly documents = signal<CampaignDocumentSummary[]>([]);
  protected readonly loading = signal(false);
  protected readonly error = signal(false);
  protected readonly labels = { book: 'Livre', notebook: 'Carnet', note: 'Note', contract: 'Contrat' };
  protected readonly query = signal('');
  protected readonly filter = signal('');
  protected readonly selected = signal<CampaignDocumentDetail | null>(null);
  protected readonly editing = signal(false);
  protected readonly busy = signal(false);
  protected readonly message = signal('');
  protected readonly title = signal('');
  protected readonly type = signal<CharacterDocumentType>('book');
  protected readonly content = signal('');
  protected readonly charactersError = signal(false);
  protected readonly charactersLoading = signal(true);
  protected readonly names = signal<Record<number, string>>({});
  protected readonly types: CharacterDocumentType[] = ['book', 'notebook', 'note', 'contract'];
  protected readonly filtered = computed(() => this.documents().filter(d => (!this.filter() || d.type === this.filter()) && d.title.toLocaleLowerCase().includes(this.query().trim().toLocaleLowerCase())));
  protected readonly html = computed(() => renderDocumentMarkdown(this.editing() ? this.content() : this.selected()?.content ?? ''));
  protected readonly dirty = computed(() => this.editing() && (this.title() !== (this.selected()?.title ?? '') || this.content() !== (this.selected()?.content ?? '') || this.type() !== (this.selected()?.type ?? 'book')));
  constructor() {
    this.load();
    inject(CharacterApiService).list(this.campaignId).pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.charactersLoading.set(false))).subscribe({next: chars => this.names.set(Object.fromEntries(chars.map(c => [c.id, c.name]))), error: () => this.charactersError.set(true)});
  }
  protected readonly recipients = computed(() => {
    const names = { ...this.names() };
    for (const a of this.selected()?.assignments ?? []) names[a.characterId] ??= a.characterName;
    return Object.entries(names).map(([id, name]) => ({ id: Number(id), name })).sort((a,b) => a.name.localeCompare(b.name));
  });
  protected permission(id: number): string {
    const a = this.selected()?.assignments.find(a => a.characterId === id);
    return a ? (a.canEdit ? 'edit' : 'read') : 'none';
  }
  protected changePermission(id: number, value: string, control: HTMLSelectElement): void {
    const d = this.selected();
    const previous = this.permission(id);
    control.value = previous;
    if (!d || this.busy() || this.editing() || id === d.createdByCharacterId || value === previous || !['none','read','edit'].includes(value)) return;
    this.busy.set(true); this.message.set('');
    const request: Observable<DocumentAssignment | undefined> = value === 'none' ? this.api.revoke(this.campaignId, d.id, id).pipe(map(() => undefined)) : this.api.assign(this.campaignId, d.id, id, value === 'edit');
    request.pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false))).subscribe({
      next: assignment => {
        const assignments = d.assignments.filter(a => a.characterId !== id);
        if (assignment) assignments.push(assignment);
        this.selected.set({ ...d, assignments, recipientCount: assignments.length });
        this.documents.update(items => items.map(item => item.id === d.id ? { ...item, recipientCount: assignments.length } : item));
        control.value = value;
      },
      error: () => this.message.set('Impossible de modifier les permissions. Réessayez ou rechargez le document.'),
    });
  }
  protected author(d: CampaignDocumentSummary): string { return d.createdByCharacterId === null ? 'MJ' : this.names()[d.createdByCharacterId] ?? `Personnage #${d.createdByCharacterId}`; }
  canLeavePreparation(): boolean { return !this.busy() && (!this.dirty() || window.confirm('Quitter sans enregistrer ?')); }
  @HostListener('window:beforeunload', ['$event']) beforeUnload(event: BeforeUnloadEvent): void { if (this.dirty() || this.busy()) { event.preventDefault(); event.returnValue = ''; } }
  protected select(id: number): void {
    if (!this.canLeavePreparation()) return;
    this.editing.set(false); this.busy.set(true); this.message.set('');
    this.api.read(this.campaignId, id).pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false))).subscribe({next: d => this.selected.set(d), error: () => this.message.set('Impossible de lire ce document.')});
  }
  protected edit(create = false): void {
    if (!this.canLeavePreparation()) return;
    if (create) this.selected.set(null);
    const d = this.selected(); this.title.set(d?.title ?? ''); this.type.set(d?.type ?? 'book'); this.content.set(d?.content ?? ''); this.editing.set(true); this.message.set('');
  }
  protected cancel(): void { if (this.canLeavePreparation()) this.editing.set(false); }
  protected save(): void {
    if (this.busy() || !this.title().trim()) return;
    const payload = {title: this.title().trim(), type: this.type(), content: this.content()};
    const d = this.selected(); this.busy.set(true); this.message.set('');
    (d ? this.api.update(this.campaignId, d.id, payload) : this.api.create(this.campaignId, payload)).pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false))).subscribe({next: doc => { this.selected.set(doc); this.editing.set(false); this.load(); }, error: () => this.message.set('Impossible d’enregistrer le document.')});
  }
  protected remove(): void {
    const d = this.selected(); if (!d || this.busy() || !window.confirm('Supprimer définitivement ce document pour tous ses destinataires ?')) return;
    this.busy.set(true); this.message.set('');
    this.api.delete(this.campaignId, d.id).pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false))).subscribe({next: () => { this.selected.set(null); this.editing.set(false); this.load(); }, error: () => this.message.set('Impossible de supprimer le document.')});
  }

  protected readonly tools = [
    { label: 'Titre', prefix: '# ', suffix: '', sample: 'Titre', line: true },
    { label: 'Gras', prefix: '**', suffix: '**', sample: 'texte', line: false },
    { label: 'Italique', prefix: '*', suffix: '*', sample: 'texte', line: false },
    { label: 'Liste', prefix: '- ', suffix: '', sample: 'élément', line: true },
    { label: '1. Liste', prefix: '1. ', suffix: '', sample: 'élément', line: true },
    { label: 'Citation', prefix: '> ', suffix: '', sample: 'citation', line: true },
    { label: 'Séparateur', prefix: '\n---\n', suffix: '', sample: '', line: true },
    { label: 'Lien', prefix: '[', suffix: '](https://example.com)', sample: 'lien', line: false },
  ];
  protected format(area: HTMLTextAreaElement, tool: (typeof this.tools)[number]): void {
    if (this.busy() || !this.editing()) return;
    const start = area.selectionStart;
    const end = area.selectionEnd;
    const value = this.content();
    const selected = value.slice(start, end) || tool.sample;
    const prefix = (tool.line && start > 0 && value[start - 1] !== '\n' ? '\n' : '') + tool.prefix;
    const inserted = prefix + selected + tool.suffix;
    const next = value.slice(0, start) + inserted + value.slice(end);
    this.content.set(next);
    area.value = next;
    area.focus();
    area.setSelectionRange(start + prefix.length, start + prefix.length + selected.length);
  }
  protected load(): void {
    if (this.loading()) return;
    this.loading.set(true);
    this.error.set(false);
    this.api.list(this.campaignId).pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.loading.set(false))).subscribe({
      next: documents => this.documents.set(documents),
      error: () => this.error.set(true),
    });
  }
}
