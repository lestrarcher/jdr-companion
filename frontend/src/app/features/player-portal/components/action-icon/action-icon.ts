import { ChangeDetectionStrategy, Component, computed, input, signal } from '@angular/core';

/** A decorative fixed-action icon, with the original Bootstrap fallback. */
@Component({
  selector: 'app-action-icon',
  standalone: true,
  template: `
    @if (visibleUrl(); as url) {
      <img [src]="url" alt="" (error)="markFailed(url)" loading="lazy" />
    } @else {
      <i class="bi" [class]="fallback()" aria-hidden="true"></i>
    }
  `,
  styles: `
    :host {
      display: inline-grid;
      place-items: center;
      width: var(--action-icon-size, 2.8rem);
      height: var(--action-icon-size, 2.8rem);
      flex: 0 0 var(--action-icon-size, 2.8rem);
      vertical-align: middle;
      color: var(--turn-color, currentColor);
    }
    img { display: block; width: 100%; height: 100%; object-fit: contain; }
    i { font-size: var(--action-icon-font-size, 1.65rem); line-height: 1; }
  `,
  host: { 'aria-hidden': 'true' },
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ActionIcon {
  readonly src = input<string | undefined>();
  readonly defaultSrc = input<string | undefined>();
  readonly fallbackSrc = input<string | undefined>();
  readonly fallback = input('bi-stars');
  private readonly failedUrls = signal<ReadonlySet<string>>(new Set());
  protected readonly visibleUrl = computed(() =>
    [this.src(), this.defaultSrc(), this.fallbackSrc()].find(url => !!url && !this.failedUrls().has(url)),
  );
  protected markFailed(url: string): void {
    this.failedUrls.update(failed => new Set([...failed, url]));
  }
}
