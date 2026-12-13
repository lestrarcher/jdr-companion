import { Component, input } from '@angular/core';

export interface SpellPresentation {
  iconUrl?: string;
  id: number; name: string; level: number | null; school?: string | null; source?: string;
  castingTime?: string | null; casting_time?: string | null; castingTimeText?: string | null; casting_time_text?: string | null;
  range?: string | null; duration?: string | null; description?: string | null; higherLevels?: string | null;
  verbal?: boolean; somatic?: boolean; material?: boolean; materialDescription?: string | null;
  ritual?: boolean; concentration?: boolean; is_ritual?: boolean; is_concentration?: boolean;
}

export function spellSchoolLabel(school: string | null | undefined): string {
  return ({ abjuration: 'Abjuration', conjuration: 'Invocation', divination: 'Divination', enchantment: 'Enchantement',
    evocation: 'Évocation', illusion: 'Illusion', necromancy: 'Nécromancie', transmutation: 'Transmutation' }[school ?? ''] ?? school ?? '—');
}

@Component({
  selector: 'app-spell-detail',
  templateUrl: './spell-detail.html',
  styleUrl: './spell-detail.scss',
})
export class SpellDetail {
  readonly spell = input.required<SpellPresentation>();
  readonly origin = input('');
  readonly schoolLabel = spellSchoolLabel;
  components(spell: SpellPresentation): string {
    return [spell.verbal ? 'V' : '', spell.somatic ? 'S' : '', spell.material ? 'M' : ''].filter(Boolean).join(', ') || '—';
  }
}
