import { Component, computed, input, output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { CommonActionGrant, CommonActionGrantConfiguration, GRANT_ACTIONS, GRANT_SECTIONS } from '@core/models/common-action-grant.model';

@Component({
  selector: 'app-common-action-grants-editor',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './common-action-grants-editor.html',
  styleUrl: './common-action-grants-editor.scss',
})
export class CommonActionGrantsEditor {
  readonly value = input<CommonActionGrantConfiguration | null>(null);
  readonly valueChange = output<CommonActionGrantConfiguration | null>();
  readonly disabled = input(false);
  readonly feature = input(true);
  readonly resourceLinked = input(false);
  protected readonly actions = GRANT_ACTIONS;
  protected readonly sections = GRANT_SECTIONS;
  protected readonly grants = computed(() => this.value()?.grants ?? []);
  protected readonly duplicate = computed(() => {
    const keys = this.grants().map(grant => grant.section + ':' + grant.action);
    return new Set(keys).size !== keys.length;
  });
  protected readonly requiresResource = computed(() => this.grants().some(grant => grant.cost > 0) && !this.resourceLinked());

  protected add(): void {
    if (this.disabled() || this.grants().length >= 30) return;
    const existing = new Set(this.grants().map(g => g.section + ':' + g.action));
    const activationOrder = [...GRANT_SECTIONS].sort((a, b) => Number(b.id === 'bonus') - Number(a.id === 'bonus'));
    for (const section of activationOrder) {
      const action = GRANT_ACTIONS.find(a => !existing.has(section.id + ':' + a.id));
      if (!action) continue;
      this.emit([...this.grants(), { action: action.id, section: section.id, cost: 0, condition: '', effect: '' }]);
      return;
    }
  }
  protected update(index: number, patch: Partial<CommonActionGrant>): void {
    if (this.disabled()) return;
    this.emit(this.grants().map((grant, i) => i === index ? {...grant, ...patch} : grant));
  }
  protected remove(index: number): void {
    if (this.disabled()) return;
    this.emit(this.grants().filter((_, i) => i !== index));
  }
  protected toggleHide(hideParent: boolean): void {
    if (this.disabled() || !this.feature()) return;
    this.emit(this.grants(), hideParent);
  }
  private emit(grants: CommonActionGrant[], hideParent = this.value()?.hideParent ?? false): void {
    this.valueChange.emit(grants.length ? { hideParent: this.feature() && hideParent, grants } : null);
  }
}
