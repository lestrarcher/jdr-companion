import { Component, DestroyRef, inject, input, OnInit, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subject, of, timer, switchMap, catchError } from 'rxjs';
import { MagicItemApiService, SpellOption } from '../../../../../core/services/magic-item-api.service';
interface Entry { spellId: number; name: string; level: number; }
interface Book { id: number; name: string; characterId: number | null; pactTome: boolean; spells: Entry[]; }
@Component({selector:'app-item-spellbook', standalone:true, imports:[FormsModule], templateUrl:'./item-spellbook.html', styleUrl:'./item-spellbook.scss'})
export class ItemSpellbook implements OnInit {
  readonly itemId = input.required<number>();
  readonly campaignId = input.required<number>();
  private readonly http = inject(HttpClient);
  private readonly api = inject(MagicItemApiService);
  private readonly destroy = inject(DestroyRef);
  private readonly searches = new Subject<string>();
  readonly books = signal<Book[]>([]);
  readonly selected = signal<number | null>(null);
  readonly options = signal<SpellOption[]>([]);
  readonly busy = signal(false);
  readonly error = signal('');
  query = '';
  private url(): string { return `/api/campaigns/${this.campaignId()}/magic-items/${this.itemId()}/spellbooks`; }
  constructor() {
    this.searches.pipe(switchMap(q => q.trim() ? timer(300).pipe(switchMap(() => this.api.searchSpells(q)), catchError(() => { this.error.set('Recherche impossible.'); return of([] as SpellOption[]); })) : of([] as SpellOption[])), takeUntilDestroyed(this.destroy)).subscribe(rows => this.options.set(rows.filter(s => s.level > 0)));
  }
  ngOnInit(): void { this.load(); }
  load(preferred?: number): void {
    this.busy.set(true); this.error.set('');
    this.http.get<{books:Book[]}>(this.url()).pipe(takeUntilDestroyed(this.destroy)).subscribe({next:r=>{this.books.set(r.books); this.selected.set(preferred ?? this.selected() ?? r.books[0]?.id ?? null); this.busy.set(false);},error:e=>this.fail(e)});
  }
  search(q:string):void { this.query=q; this.options.set([]); this.searches.next(q); }
  create():void {
    if(this.busy()) return; this.busy.set(true); this.error.set('');
    this.api.createReservedSpellbook(this.campaignId(),this.itemId(),[]).pipe(takeUntilDestroyed(this.destroy)).subscribe({next:r=>this.load(r.id),error:e=>this.fail(e)});
  }
  edit(book:Book,spellId:number,add:boolean):void {
    if(this.busy() || book.pactTome) return;
    this.busy.set(true); this.error.set('');
    this.http.put<{spells:Entry[]}>(`${this.url()}/${book.id}`,{spellId,add}).pipe(takeUntilDestroyed(this.destroy)).subscribe({next:r=>{this.books.update(rows=>rows.map(b=>b.id===book.id?{...b,spells:r.spells}:b));this.busy.set(false);this.search('');},error:e=>this.fail(e)});
  }
  private fail(e:{error?:{message?:string}}):void { this.busy.set(false);this.error.set(e.error?.message ?? 'Opération impossible.'); }
}
