import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';

export type PlayerPortalTab = 'overview' | 'status' | 'player-turn' | 'statistics' | 'features' | 'spells' | 'possessions' | 'wild-shapes' | 'progressions';

@Component({
  selector: 'app-player-portal-tabs',
  standalone: true,
  templateUrl: './player-portal-tabs.html',
  styleUrl: './player-portal-tabs.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PlayerPortalTabs {
  readonly activeTab = input.required<PlayerPortalTab>();
  readonly desktopView = input.required<boolean>();
  readonly hasProgressions = input(false);
  readonly hasWildShapes = input.required<boolean>();
  readonly tabSelected = output<PlayerPortalTab>();
}
