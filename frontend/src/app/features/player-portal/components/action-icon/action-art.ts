/** Fixed presentation-only art for the common rules in the turn panel. */
const RULE_ART: Readonly<Record<string, string>> = {
  attack: 'attack.webp',
  dash: 'dash.webp',
  disengage: 'disengage.webp',
  dodge: 'dodge.png',
  help: 'help.webp',
  hide: 'hide.webp',
  search: 'search.webp',
  'two-weapons': 'off-hand-attack.webp',
  jump: 'jump.webp',
  difficult: 'difficult-terrain.webp',
  stand: 'stand.webp',
  shove: 'shove.webp',
  unarmed: 'unarmed-strike.webp',
  improvised: 'improvised-weapon.webp',
  opportunity: 'opportunity-attack.webp',
};

const SECTION_ART: Readonly<Record<string, string>> = {
  action: 'action.webp',
  bonus: 'bonus-action.webp',
  reaction: 'reaction.webp',
  movement: 'movement.webp',
};

function artUrl(art: Readonly<Record<string, string>>, id: string): string | undefined {
  const filename = Object.hasOwn(art, id) ? art[id] : undefined;
  return filename ? '/assets/icons/actions/' + filename : undefined;
}

const BONUS_ART: Readonly<Record<string, string>> = {
  dash: 'bonus-dash.webp',
  disengage: 'bonus-disengage.webp',
};

export function ruleArtUrl(id: string, section?: string): string | undefined {
  return (section === 'bonus' ? artUrl(BONUS_ART, id) : undefined) ?? artUrl(RULE_ART, id);
}

export function ruleIconKey(section: string, id: string): string {
  return section + '-' + id;
}

/** Shared preview of the same static defaults as the turn panel. */
export function defaultActionArtUrl(key: string): string | undefined {
  const separator = key.indexOf('-');
  if (separator <= 0) return undefined;
  const section = key.slice(0, separator);
  const id = key.slice(separator + 1);
  return section === 'section' ? sectionArtUrl(id) : ruleArtUrl(id, section);
}

export function fallbackActionArtUrl(key: string): string | undefined {
  const separator = key.indexOf('-');
  if (separator <= 0) return undefined;
  const section = key.slice(0, separator);
  const id = key.slice(separator + 1);
  return section === 'section' ? sectionArtUrl(id) : ruleArtUrl(id);
}

export function sectionArtUrl(id: string): string | undefined {
  return artUrl(SECTION_ART, id);
}
