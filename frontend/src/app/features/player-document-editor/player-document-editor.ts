import { Title } from '@angular/platform-browser';
import { Component, computed, DestroyRef, HostListener, inject, OnInit, signal } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { PublicCharacterDocumentApiService } from '@core/services/public-character-document-api.service';
import { CharacterDocumentDetail } from '@core/models/character-document.model';
import { MarkdownHelp, renderDocumentMarkdown } from '@core/components/document-markdown';

@Component({
  standalone: true,
  imports: [MarkdownHelp],
  templateUrl: './player-document-editor.html',
  styleUrl: './player-document-editor.scss',
})
export class PlayerDocumentEditor implements OnInit {
  private readonly pageTitle = inject(Title);
  private readonly api = inject(PublicCharacterDocumentApiService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  private readonly token = this.route.snapshot.paramMap.get('accessToken') ?? '';
  private readonly id = Number(this.route.snapshot.paramMap.get('documentId'));
  protected readonly original = signal<CharacterDocumentDetail | null>(null);
  protected readonly title = signal('');
  protected readonly content = signal('');
  protected readonly loading = signal(true);
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly preview = signal(false);
  protected readonly html = computed(() => renderDocumentMarkdown(this.content()));
  protected readonly dirty = computed(() => !!this.original() && (this.title() !== this.original()?.title || this.content() !== this.original()?.content));
  ngOnInit(): void {
    this.api.read(this.token, this.id).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: doc => { this.original.set(doc); this.title.set(doc.title); this.content.set(doc.content); this.pageTitle.setTitle(`${doc.title} — JdR Companion`); this.loading.set(false); },
      error: () => { this.error.set('Impossible de charger ce document.'); this.loading.set(false); },
    });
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
    if (this.busy() || !this.original()?.canEdit) return;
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
  canLeavePreparation(): boolean { return !this.busy() && (!this.dirty() || window.confirm('Quitter sans enregistrer les modifications ?')); }
  @HostListener('window:beforeunload', ['$event'])
  beforeUnload(event: BeforeUnloadEvent): void { if (this.dirty() || this.busy()) { event.preventDefault(); event.returnValue = ''; } }
  protected back(select = true): void {
    const p = this.route.snapshot.paramMap;
    void this.router.navigate(['/campaigns', p.get('campaignId'), 'sessions', p.get('sessionId'), 'player', this.token], { queryParams: { tab: 'possessions', ...(select ? { document: this.id } : {}) } });
  }
  protected save(): void {
    if (this.busy() || !this.original()?.canEdit || !this.title().trim()) return;
    this.busy.set(true); this.error.set('');
    this.api.update(this.token, this.id, { title: this.title().trim(), content: this.content() }).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: doc => { this.original.set(doc); this.title.set(doc.title); this.content.set(doc.content); this.busy.set(false); this.back(); },
      error: () => { this.busy.set(false); this.error.set('Impossible d’enregistrer le document.'); },
    });
  }
  protected remove(): void {
    if (this.busy() || !this.original()?.canDelete || !window.confirm('Supprimer définitivement ce carnet ?')) return;
    this.busy.set(true); this.error.set('');
    this.api.delete(this.token, this.id).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: () => { this.original.set(null); this.busy.set(false); this.back(false); },
      error: () => { this.busy.set(false); this.error.set('Impossible de supprimer le carnet.'); },
    });
  }
}
