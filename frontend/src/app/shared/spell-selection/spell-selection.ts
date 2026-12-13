import { Component, ElementRef, Injector, TemplateRef, afterNextRender, computed, inject, input, signal, viewChild } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { SpellDetail, SpellPresentation, spellSchoolLabel } from './spell-detail';
import { spellArtwork } from '../../features/player-portal/components/spell-quick-list/spell-quick-list';

/** Presentation only: callers own selection, eligibility, quotas and persistence. */
@Component({
  selector: 'app-spell-selection',
  imports: [NgTemplateOutlet, SpellDetail],
  templateUrl: './spell-selection.html',
  styleUrl: './spell-selection.scss',
})
export class SpellSelection {
  readonly spells = input.required<SpellPresentation[]>();
  readonly selectedIds = input<number[]>([]);
  readonly actions = input<TemplateRef<{ $implicit: SpellPresentation }> | null>(null);
  readonly selectedLabel = input('Sélectionné');
  readonly level = signal<number | null>(null);
  readonly query = signal('');
  readonly inspectedId = signal<number | null>(null);
  readonly inspected = computed(() => this.spells().find(s => s.id === this.inspectedId()));
  readonly levels = computed(() => [...new Set(this.spells().map(s => s.level))].sort((a, b) => (a ?? 0) - (b ?? 0)));
  readonly groups = computed(() => {
    const query = this.query().trim().toLocaleLowerCase('fr');
    const spells = this.spells().filter(s => (this.level() === null || s.level === this.level()) && s.name.toLocaleLowerCase('fr').includes(query));
    return this.levels().map(level => ({ level, spells: spells.filter(s => s.level === level).sort((a, b) => a.name.localeCompare(b.name, 'fr')) })).filter(group => group.spells.length);
  });
  readonly schoolLabel = spellSchoolLabel;
  private readonly injector = inject(Injector);
  private readonly panel = viewChild<ElementRef<HTMLElement>>('panel');
  private readonly searchBox = viewChild<ElementRef<HTMLInputElement>>('searchBox');
  private trigger: HTMLElement | null = null;
  artwork(spell: SpellPresentation): string | null { return spellArtwork({ spellId: spell.id, school: spell.school ?? null, details: spell.iconUrl ? { iconUrl: spell.iconUrl } : undefined }); }
  onArtError(event: Event, spell: SpellPresentation): void {
    const image = event.target as HTMLImageElement;
    const fallback = spellArtwork({ spellId: 0, school: spell.school ?? null });
    if (fallback && image.getAttribute('src') !== fallback) image.src = fallback;
    else image.hidden = true;
  }
  inspect(spell: SpellPresentation, event: Event): void {
    this.trigger = event.currentTarget as HTMLElement;
    this.inspectedId.set(spell.id);
    afterNextRender(() => {
      this.panel()?.nativeElement.focus({ preventScroll: true });
      this.panel()?.nativeElement.scrollIntoView({ block: 'start' });
    }, { injector: this.injector });
  }
  close(): void {
    this.inspectedId.set(null);
    afterNextRender(() => {
      if (this.trigger?.isConnected) {
        this.trigger.focus({ preventScroll: true });
        this.trigger.scrollIntoView({ block: 'center' });
      } else this.searchBox()?.nativeElement.focus();
    }, { injector: this.injector });
  }
}
