import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  input,
  output,
  OnInit,
  OnChanges,
  SimpleChanges,
  signal,
  DestroyRef,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { PublicCharacterDocumentApiService } from '@core/services/public-character-document-api.service';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { renderDocumentMarkdown, MarkdownHelp } from '@core/components/document-markdown';
import type { CharacterDocumentDetail, CharacterDocumentSummary } from '@core/models/character-document.model';
import { HttpErrorResponse } from '@angular/common/http';
import { SpellbookCopy } from './components/spellbook-copy/spellbook-copy';
import { InventoryItemCard } from './components/inventory-item-card/inventory-item-card';
import { InventoryItemCreator } from './components/inventory-item-creator/inventory-item-creator';

import {
  CharacterMagicItemInventoryResponse,
  CharacterMagicItemResponse,
  MagicItemRarity,
  MagicItemResponse,
  PublicCharacterMagicItemApiService,
} from '@core/services/public-character-magic-item-api.service';

@Component({
  selector: 'app-character-magic-items',
  standalone: true,
  imports: [SpellbookCopy, InventoryItemCard, InventoryItemCreator, RouterLink, MarkdownHelp],
  templateUrl: './character-magic-items.html',
  styleUrl: './character-magic-items.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class CharacterMagicItems implements OnInit, OnChanges {
  readonly equipmentChanged = output<void>();
  readonly readonly = input(false);
  readonly accessToken = input.required<string>();
  readonly refreshRevision = input(0);

  ngOnChanges(changes: SimpleChanges): void {
    if (changes['refreshRevision'] && !changes['refreshRevision'].firstChange) {
      this.loadInventory();
      this.loadDocuments();
    }
    if (changes['accessToken'] && !changes['accessToken'].firstChange) {
      this.documents.set([]);
      this.selectedDocumentId.set(null);
      this.notebookOpen.set(false);
      this.loadDocuments();
    }
  }

  protected onInitialSpellsSaved(): void { this.loadInventory(); }
  protected onInventoryCreated(inventory: CharacterMagicItemInventoryResponse): void {
    this.inventory.set(inventory);
    this.successMessage.set('Inventaire mis à jour.');
    this.equipmentChanged.emit();
  }
  protected onSpellCopied(message: string): void {
    this.successMessage.set(message);
    this.loadInventory();
  }

  private readonly magicItemApi =
    inject(PublicCharacterMagicItemApiService);

  protected readonly inventory =
    signal<CharacterMagicItemInventoryResponse | null>(null);

  protected readonly successMessage = signal<string | null>(null);
  protected readonly loading = signal(true);
  protected readonly expandedItemId = signal<number | null>(null);
  protected readonly pendingAction = signal<{ item: CharacterMagicItemResponse; kind: 'consume' | 'discard' } | null>(null);
  protected readonly discardQuantity = signal(1);

  private readonly documentApi = inject(PublicCharacterDocumentApiService);
  private readonly destroyRef = inject(DestroyRef);
  private documentRequest = 0;
  private detailRequest = 0;
  private readonly route = inject(ActivatedRoute);
  private initialDocument = Number(this.route.snapshot.queryParamMap?.get('document'));
  protected readonly editorLink = computed(() => ['documents', this.selectedDocumentId(), 'edit']);
  protected readonly documentDetail = signal<CharacterDocumentDetail | null>(null);
  protected readonly detailError = signal(false);
  protected readonly documentHtml = computed(() => {
    const detail = this.documentDetail();
    return detail && detail.id === this.selectedDocumentId() ? renderDocumentMarkdown(detail.content) : '';
  });
  protected readonly notebookOpen = signal(false);
  protected readonly notebookTitle = signal('');
  protected readonly notebookContent = signal('');
  protected readonly notebookSaving = signal(false);
  protected readonly notebookError = signal(false);
  protected openNotebook(): void {
    if (this.readonly() || this.notebookSaving()) return;
    this.notebookTitle.set(''); this.notebookContent.set(''); this.notebookError.set(false);
    this.notebookOpen.set(true);
  }
  protected createNotebook(): void {
    const title = this.notebookTitle().trim();
    if (!title || title.length > 200 || this.readonly() || this.notebookSaving()) return;
    const token = this.accessToken();
    this.notebookSaving.set(true); this.notebookError.set(false);
    this.documentApi.create(token, { title, content: this.notebookContent() }).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: doc => {
        this.notebookSaving.set(false);
        if (token !== this.accessToken()) return;
        this.notebookOpen.set(false);
        this.changeCategory('');
        this.documents.update(items => [...items.filter(item => item.id !== doc.id), doc]);
        this.selectedDocumentId.set(doc.id);
        this.detailRequest++;
        this.documentDetail.set(doc);
        this.detailError.set(false);
        this.loadDocuments();
      },
      error: () => { this.notebookSaving.set(false); if (token === this.accessToken()) this.notebookError.set(true); },
    });
  }
  protected loadDocumentDetail(id: number): void {
    const request = ++this.detailRequest;
    const token = this.accessToken();
    this.documentDetail.set(null); this.detailError.set(false);
    this.documentApi.read(token, id).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: detail => { if (request === this.detailRequest && token === this.accessToken() && id === this.selectedDocumentId()) this.documentDetail.set(detail); },
      error: () => { if (request === this.detailRequest && token === this.accessToken() && id === this.selectedDocumentId()) this.detailError.set(true); },
    });
  }
  protected readonly documents = signal<CharacterDocumentSummary[]>([]);
  protected readonly documentsLoading = signal(true);
  protected readonly documentsError = signal(false);
  protected readonly selectedDocumentId = signal<number | null>(null);
  protected readonly selectedDocument = computed(() => this.documents().find(d => d.id === this.selectedDocumentId()) ?? null);
  private loadDocuments(): void {
    const request = ++this.documentRequest;
    this.documentsLoading.set(true);
    this.documentsError.set(false);
    this.documentApi.list(this.accessToken()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: documents => {
        if (request !== this.documentRequest) return;
        this.documents.set(documents);
        this.documentsLoading.set(false);
        if (!this.selectedDocument()) this.selectedDocumentId.set(null);
        if (this.initialDocument && documents.some(doc => doc.id === this.initialDocument)) {
          this.selectedDocumentId.set(this.initialDocument);
          this.loadDocumentDetail(this.initialDocument);
        }
        this.initialDocument = 0;
      },
      error: () => {
        if (request !== this.documentRequest) return;
        this.documents.set([]);
        this.selectedDocumentId.set(null);
        this.documentsLoading.set(false);
        this.documentsError.set(true);
      },
    });
  }
  protected retryDocuments(): void { this.loadDocuments(); }
  protected toggleDocument(id: number, event?: MouseEvent): void {
    const closing = this.selectedDocumentId() === id;
    this.handleMobileScroll(closing, event);
    this.expandedItemId.set(null);
    this.selectedDocumentId.set(closing ? null : id);
    if (!closing) this.loadDocumentDetail(id);
    else { this.detailRequest++; this.documentDetail.set(null); }
  }
  protected documentSymbol(type: string): string {
    return ({ book: '📕', notebook: '📓', note: '📝', contract: '📜' } as Record<string, string>)[type] ?? '📄';
  }
  protected readonly categoryFilter = signal('');
  protected categoryLabel(category: string): string {
    const labels: Record<string, string> = {
      'document:book': 'Livre', 'document:notebook': 'Carnet',
      'document:note': 'Note', 'document:contract': 'Contrat',
      gear: 'Équipement', weapon: 'Arme', armor: 'Armure', shield: 'Bouclier',
      potion: 'Potion', scroll: 'Parchemin', spellbook: 'Grimoire', other: 'Autre',
      ring: 'Anneau', staff: 'Bâton', wand: 'Baguette', rod: 'Sceptre',
      wondrous: 'Objet merveilleux', 'wondrous-item': 'Objet merveilleux',
      wondrous_item: 'Objet merveilleux',
    };
    return labels[category] ?? category;
  }
  protected readonly availableCategories = computed(() =>
    [...new Set([...this.ownedItems().map(item => item.magicItem.category), ...this.documents().map(d => `document:${d.type}`)])]
      .sort((a, b) => this.categoryLabel(a).localeCompare(this.categoryLabel(b), 'fr')));
  protected readonly activeCategory = computed(() =>
    this.availableCategories().includes(this.categoryFilter()) ? this.categoryFilter() : '');
  protected changeCategory(category: string): void {
    this.categoryFilter.set(category);
    this.selectedDocumentId.set(null);
    this.expandedItemId.set(null);
    this.mobileScroll = null;
  }
  protected readonly sortOrder = signal<'asc' | 'desc'>('asc');
  protected readonly selectedItem = computed(() => this.ownedItems().find(item => item.id === this.expandedItemId()) ?? null);
  protected itemSymbol(item: CharacterMagicItemResponse): string {
    if (item.magicItem.isSpellScroll) return '📜';
    const symbols: Record<string, string> = { potion: '⚗', ring: '◉', weapon: '⚔', armor: '⛨', spellbook: '📖', scroll: '📜', wand: '✦', staff: '⚚', rod: '⚚', 'wondrous-item': '◇' };
    return symbols[item.magicItem.category] ?? '◇';
  }
  protected readonly sortedItems = computed(() => this.ownedItems().filter(item => !this.activeCategory() || item.magicItem.category === this.activeCategory()).sort((a, b) =>
    (this.sortOrder() === 'asc' ? 1 : -1) * (a.inscribedSpellName ?? a.magicItem.name).localeCompare(b.inscribedSpellName ?? b.magicItem.name, 'fr', { sensitivity: 'base' }) || a.id - b.id));
  protected readonly gridEntries = computed(() => {
    const category = this.activeCategory();
    const entries = [
      ...this.sortedItems().map(item => ({ kind: 'item' as const, key: `item:${item.id}`, title: item.inscribedSpellName ?? item.magicItem.name, item })),
      ...this.documents().filter(d => !category || category === `document:${d.type}`).map(document => ({ kind: 'document' as const, key: `document:${document.id}`, title: document.title, document })),
    ];
    return entries.sort((a, b) => (this.sortOrder() === 'asc' ? 1 : -1) * a.title.localeCompare(b.title, 'fr', { sensitivity: 'base' }) || a.key.localeCompare(b.key));
  });
  protected readonly totalWeightGrams = computed(() => this.ownedItems().reduce((sum, item) =>
    sum + (item.magicItem.weightGrams ?? 0) * item.quantity, 0));
  protected readonly unknownWeight = computed(() => this.ownedItems().some(item => item.magicItem.weightGrams == null));
  protected formatWeight(grams: number): string {
    return grams >= 1000 ? `${(grams / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 2 })} kg` : `${grams} g`;
  }
  protected formatPrice(copper: number | null | undefined): string {
    if (copper == null) return 'Non renseigné';
    if (copper === 0) return '0 pc';
    return copper >= 100 ? `${(copper / 100).toLocaleString('fr-FR', { maximumFractionDigits: 2 })} po` : `${copper} pc`;
  }
  private mobileScroll: { element: HTMLElement; top: number; tile: HTMLElement } | null = null;

  protected toggleDetails(id: number, event?: MouseEvent): void {
    const closing = this.expandedItemId() === id;
    this.handleMobileScroll(closing, event);
    this.selectedDocumentId.set(null);
    this.expandedItemId.set(closing ? null : id);
  }
  private handleMobileScroll(closing: boolean, event?: MouseEvent): void {
    if (window.matchMedia('(max-width: 900px)').matches) {
      if (!closing && event?.currentTarget instanceof HTMLElement) {
        const tile = event.currentTarget;
        let element = tile.parentElement;
        while (element && !/auto|scroll/.test(getComputedStyle(element).overflowY)) {
          element = element.parentElement;
        }
        element ??= document.scrollingElement as HTMLElement | null;
        if (element) this.mobileScroll = { element, top: element.scrollTop, tile };
      }
      if (closing && this.mobileScroll) {
        const saved = this.mobileScroll;
        this.mobileScroll = null;
        requestAnimationFrame(() => {
          if (!saved.element.isConnected) return;
          saved.tile.focus({ preventScroll: true });
          saved.element.scrollTop = saved.top;
        });
      }
    }
  }
  protected askConsume(item: CharacterMagicItemResponse): void {
    if (this.readonly() || this.isUpdating(item)) return;
    this.pendingAction.set({ item, kind: 'consume' });
  }
  protected changeItemQuantity(item: CharacterMagicItemResponse, change: number): void {
    if (this.readonly() || this.updatingItemId() !== null || !item.quantityAdjustable) return;
    if (change === -1 && item.quantity === 1) {
      this.askDiscard(item);
      return;
    }
    this.startUpdate(item.id);
    this.successMessage.set(null);
    this.magicItemApi.update(this.accessToken(), item.id, { quantityChange: change }).subscribe({
      next: response => {
        this.inventory.set(response);
        this.equipmentChanged.emit();
        this.finishUpdate();
      },
      error: (error: HttpErrorResponse) => this.handleError(error),
    });
  }

  protected askDiscard(item: CharacterMagicItemResponse): void {
    if (this.readonly() || this.isUpdating(item)) return;
    this.discardQuantity.set(1);
    this.pendingAction.set({ item, kind: 'discard' });
  }
  protected cancelAction(): void { this.pendingAction.set(null); }
  protected confirmAction(): void {
    const action = this.pendingAction();
    if (!action || this.readonly() || this.isUpdating(action.item)) return;
    if (action.kind === 'consume') {
      this.pendingAction.set(null);
      this.consumeItem(action.item);
      return;
    }
    const quantity = this.discardQuantity();
    if (!Number.isInteger(quantity) || quantity < 1 || quantity > action.item.quantity) return;
    this.pendingAction.set(null);
    this.startUpdate(action.item.id);
    this.magicItemApi.discard(this.accessToken(), action.item.id, quantity).subscribe({
      next: response => {
        this.inventory.set(response);
        this.equipmentChanged.emit();
        this.successMessage.set(`${quantity} × ${action.item.magicItem.name} retiré de l’inventaire.`);
        this.finishUpdate();
      },
      error: (error: HttpErrorResponse) => this.handleError(error),
    });
  }

  protected readonly updatingItemId = signal<number | null>(null);
  protected readonly errorMessage = signal<string | null>(null);

  protected readonly ownedItems = computed(
    () => this.inventory()?.ownedItems ?? [],
  );

  protected readonly attunedCount = computed(
    () => this.inventory()?.attunedCount ?? 0,
  );

  protected readonly attunementLimit = computed(
    () => this.inventory()?.attunementLimit ?? 3,
  );

  protected readonly hasItems = computed(
    () => this.ownedItems().length > 0,
  );

  ngOnInit(): void {
    this.loadInventory();
    this.loadDocuments();
  }

  protected canEquip(ownedItem: CharacterMagicItemResponse): boolean {
    return ownedItem.equipped || ownedItem.magicItem.equippable === true;
  }

  protected canConsume(ownedItem: CharacterMagicItemResponse): boolean {
    return ownedItem.magicItem.category === 'potion';
  }

  protected consumeItem(ownedItem: CharacterMagicItemResponse): void {
    if (this.readonly() || this.isUpdating(ownedItem)) return;
    this.startUpdate(ownedItem.id);
    this.magicItemApi.consume(this.accessToken(), ownedItem.id).subscribe({
      next: response => {
        this.inventory.set(response);
        this.equipmentChanged.emit();
        this.successMessage.set(`1 × ${ownedItem.magicItem.name} consommé.`);
        this.finishUpdate();
      },
      error: (error: HttpErrorResponse) => this.handleError(error),
    });
  }

  protected toggleEquipped(
    ownedItem: CharacterMagicItemResponse,
  ): void {
    if (this.readonly() || !this.canEquip(ownedItem)) return;
    if (this.isUpdating(ownedItem)) {
      return;
    }

    this.startUpdate(ownedItem.id);

    this.magicItemApi
      .equip(
        this.accessToken(),
        ownedItem.id,
        !ownedItem.equipped,
      )
      .subscribe({
        next: (response) => {
          this.inventory.set(response);
          this.equipmentChanged.emit();
          this.finishUpdate();
        },
        error: (error: HttpErrorResponse) => {
          this.handleError(error);
        },
      });
  }

  protected toggleAttuned(
    ownedItem: CharacterMagicItemResponse,
  ): void {
    if (this.readonly()) return;
    if (
      this.isUpdating(ownedItem)
      || !ownedItem.magicItem.requiresAttunement
      || this.isAttunementDisabled(ownedItem)
    ) {
      return;
    }

    this.startUpdate(ownedItem.id);

    this.magicItemApi
      .attune(
        this.accessToken(),
        ownedItem.id,
        !ownedItem.attuned,
      )
      .subscribe({
        next: (response) => {
          this.inventory.set(response);
          this.equipmentChanged.emit();
          this.finishUpdate();
        },
        error: (error: HttpErrorResponse) => {
          this.handleError(error);
        },
      });
  }

  protected spendCharge(
    ownedItem: CharacterMagicItemResponse,
  ): void {
    if (this.readonly()) return;
    if (
      this.isUpdating(ownedItem)
      || ownedItem.currentCharges <= 0
    ) {
      return;
    }

    this.changeCharges(ownedItem, -1);
  }

  protected restoreCharge(
    ownedItem: CharacterMagicItemResponse,
  ): void {
    if (this.readonly()) return;
    const maximumCharges =
      ownedItem.magicItem.maximumCharges;

    if (
      this.isUpdating(ownedItem)
      || maximumCharges === null
      || ownedItem.currentCharges >= maximumCharges
      || ownedItem.magicItem.rechargeType !== 'manual'
    ) {
      return;
    }

    this.changeCharges(ownedItem, 1);
  }

  protected hasCharges(
    ownedItem: CharacterMagicItemResponse,
  ): boolean {
    return ownedItem.magicItem.maximumCharges !== null;
  }

  protected canRestoreManually(
    ownedItem: CharacterMagicItemResponse,
  ): boolean {
    return ownedItem.magicItem.rechargeType === 'manual';
  }

  protected isUpdating(
    ownedItem: CharacterMagicItemResponse,
  ): boolean {
    return this.updatingItemId() === ownedItem.id;
  }

  protected isAttunementDisabled(
    ownedItem: CharacterMagicItemResponse,
  ): boolean {
    return (
      !ownedItem.attuned
      && this.attunedCount() >= this.attunementLimit()
    );
  }

  protected rarityLabel(
    rarity: MagicItemRarity | null,
  ): string {
    const labels: Record<MagicItemRarity, string> = {
      common: 'Commun',
      uncommon: 'Peu commun',
      rare: 'Rare',
      'very-rare': 'Très rare',
      legendary: 'Légendaire',
      artifact: 'Artefact',
    };

    return rarity === null ? 'Sans rareté' : labels[rarity];
  }

  private loadInventory(): void {
    this.loading.set(true);
    this.errorMessage.set(null);

    this.magicItemApi
      .list(this.accessToken())
      .subscribe({
        next: (inventory) => {
          this.inventory.set(inventory);
          this.loading.set(false);
        },
        error: (error: HttpErrorResponse) => {
          this.loading.set(false);
          this.handleError(error);
        },
      });
  }

  private changeCharges(
    ownedItem: CharacterMagicItemResponse,
    chargeChange: number,
  ): void {
    if (this.readonly()) return;
    this.startUpdate(ownedItem.id);

    this.magicItemApi
      .changeCharges(
        this.accessToken(),
        ownedItem.id,
        chargeChange,
      )
      .subscribe({
        next: (response) => {
          this.inventory.set(response);
          this.equipmentChanged.emit();
          this.finishUpdate();
        },
        error: (error: HttpErrorResponse) => {
          this.handleError(error);
        },
      });
  }

  private startUpdate(ownedItemId: number): void {
    this.errorMessage.set(null);
    this.updatingItemId.set(ownedItemId);
  }

  private finishUpdate(): void {
    this.updatingItemId.set(null);
  }

  private handleError(error: HttpErrorResponse): void {
    const message =
      typeof error.error?.message === 'string'
        ? error.error.message
        : 'Impossible de mettre à jour les objets magiques.';

    this.errorMessage.set(message);
    this.finishUpdate();
  }
}
