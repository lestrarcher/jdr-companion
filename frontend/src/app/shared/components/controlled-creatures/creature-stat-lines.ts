import type { DAMAGE_TYPES, DamageAffinity, DamageAffinityKind, DamageType } from '../damage-affinities/damage-affinities';

const ABILITIES: Record<string, string> = {
  str:'FOR', strength:'FOR', force:'FOR', for:'FOR', dex:'DEX', dexterity:'DEX', dexterite:'DEX',
  con:'CON', constitution:'CON', int:'INT', intelligence:'INT', wis:'SAG', wisdom:'SAG', sagesse:'SAG', sag:'SAG',
  cha:'CHA', charisma:'CHA', charisme:'CHA',
};
const SKILLS: Record<string, string> = {
  acrobatics:'Acrobaties', 'animal-handling':'Dressage', arcana:'Arcanes', athletics:'Athlétisme', deception:'Tromperie',
  history:'Histoire', insight:'Intuition', intimidation:'Intimidation', investigation:'Investigation', medicine:'Médecine',
  nature:'Nature', perception:'Perception', performance:'Représentation', persuasion:'Persuasion', religion:'Religion',
  'sleight-of-hand':'Escamotage', stealth:'Discrétion', survival:'Survie',
};
const TERMS: Record<string, string> = {
  acid:'Acide', bludgeoning:'Contondant', cold:'Froid', fire:'Feu', force:'Force', lightning:'Foudre',
  necrotic:'Nécrotique', piercing:'Perforant', poison:'Poison', psychic:'Psychique', radiant:'Radiant',
  slashing:'Tranchant', thunder:'Tonnerre',
  blinded:'Aveuglé', charmed:'Charmé', deafened:'Assourdi', exhaustion:'Épuisement', frightened:'Effrayé',
  grappled:'Agrippé', incapacitated:'Neutralisé', invisible:'Invisible', paralyzed:'Paralysé', petrified:'Pétrifié',
  poisoned:'Empoisonné', prone:'À terre', restrained:'Entravé', stunned:'Étourdi', unconscious:'Inconscient',
  abyssal:'Abyssal', celestial:'Céleste', common:'Commun', draconic:'Draconique', dwarvish:'Nain', elvish:'Elfique',
  giant:'Géant', gnomish:'Gnome', goblin:'Gobelin', halfling:'Halfelin', infernal:'Infernal', orc:'Orc',
  primordial:'Primordial', sylvan:'Sylvestre', undercommon:'Commun des profondeurs', telepathy:'Télépathie',
};
const normalize = (value: string): string => value.trim().toLowerCase().normalize('NFD')
  .replace(/[\u0300-\u036f]/g, '').replace(/[\s_:]+/g, '-').replace(/-+/g, '-');
export function creatureTerm(value: string): string {
  return TERMS[normalize(value)] ?? value;
}
type Entry = {name: string; value?: unknown; kind?: 'skill' | 'save'};
type StatLine = {label: string; text: string};
const object = (value: unknown): Record<string, unknown> | null =>
  value !== null && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : null;
const text = (value: unknown): string => typeof value === 'string' ? value.trim() : '';

function bonusEntries(raw: unknown, kind?: Entry['kind']): Entry[] {
  if (typeof raw === 'string') {
    // Preserve entries with no numeric value rather than invent a bonus.
    return raw.split(/[,;\n]/).map(item => item.trim()).filter(Boolean).map(item => {
      const match = item.match(/^(.+?)\s*([+-]\d+)$/);
      return match ? {name:match[1].trim(), value:match[2], kind} : {name:item, kind};
    });
  }
  if (Array.isArray(raw)) return raw.flatMap(entry => bonusEntries(entry, kind));
  const row = object(raw);
  if (!row) return [];
  const proficiency = object(row['proficiency']);
  const named = [proficiency?.['index'], proficiency?.['name'], row['slug'], row['name'], row['skill'], row['ability']].find(v => typeof v === 'string');
  if (typeof named === 'string') return [{name:named, value:row['bonus'] ?? row['modifier'] ?? row['value'], kind}];
  return Object.entries(row).flatMap(([name,value]) => {
    if (['skills','skill','competences'].includes(name)) return bonusEntries(value,'skill');
    if (['savingThrows','saving_throws','saves','savingThrow'].includes(name)) return bonusEntries(value,'save');
    if (name === 'proficiencies') return bonusEntries(value,kind);
    if (typeof value === 'number' || typeof value === 'string') return [{name,value,kind}];
    const nested = object(value);
    return nested ? [{name,value:nested['bonus'] ?? nested['modifier'] ?? nested['value'],kind}] : [];
  });
}
function formattedBonuses(block: Record<string, unknown>): {skills: string[]; saves: string[]} {
  const entries = [
    ...bonusEntries(block['proficiencies']),
    ...bonusEntries(block['skills'],'skill'),
    ...bonusEntries(block['savingThrows'],'save'),
    ...bonusEntries(block['saving_throws'],'save'),
    ...bonusEntries(block['saves'],'save'),
  ];
  const skills = new Map<string,string>(), saves = new Map<string,string>();
  for (const entry of entries) {
    const key = normalize(entry.name);
    const rawSave = key.replace(/^(saving-throw|save)-/, '').replace(/-(saving-throw|save)$/, '');
    const isSave = entry.kind === 'save' || /^(saving-throw|save)-|-(saving-throw|save)$/.test(key) || (entry.kind !== 'skill' && Object.hasOwn(ABILITIES,key));
    const rawSkill = key.replace(/^skill-/, '');
    const name = isSave ? ABILITIES[rawSave] ?? entry.name : SKILLS[rawSkill] ?? entry.name.replace(/^skill[:\s-]+/i, '');
    const value = typeof entry.value === 'number' && Number.isFinite(entry.value) ? entry.value
      : typeof entry.value === 'string' && /^[+-]?\d+$/.test(entry.value.trim()) ? Number(entry.value) : null;
    const target = isSave ? saves : skills;
    const label = normalize(name);
    if (value !== null || !target.has(label)) target.set(label, value === null ? name : name + ' ' + (value >= 0 ? '+' : '') + value);
  }
  return {skills:[...skills.values()], saves:[...saves.values()]};
}
function formattedTerms(raw: unknown): string[] {
  if (typeof raw === 'string') return raw.trim() && raw.trim() !== '—' ? [creatureTerm(raw.trim())] : [];
  if (Array.isArray(raw)) return raw.flatMap(formattedTerms);
  const row = object(raw);
  if (!row) return [];
  const name = text(row['translatedName']) || text(row['name']) || text(row['index']) || text(row['type']);
  const description = text(row['translatedDescription']) || text(row['description']) || text(row['desc']);
  const condition = text(row['condition']) || text(row['note']) || (description !== name ? description : '');
  if (name) return [creatureTerm(name) + (condition ? ' (' + condition + ')' : '')];
  if (description) return [description];
  return Object.entries(row).flatMap(([key,value]) =>
    value === true ? [creatureTerm(key)] : typeof value === 'string' && value.trim() ? [creatureTerm(key) + ' (' + value.trim() + ')'] : []);
}

function statValues(block: Record<string, unknown>): Record<string, string[]> {
  const {skills,saves} = formattedBonuses(block);
  const terms = (...keys: string[]) => [...new Set(keys.flatMap(key => formattedTerms(block[key])))];
  return {
    saves, skills,
    damageResistances:terms('damageResistances','damage_resistances','resistances'),
    damageImmunities:terms('damageImmunities','damage_immunities','immunities'),
    damageVulnerabilities:terms('damageVulnerabilities','damage_vulnerabilities','vulnerabilities'),
    conditionImmunities:terms('conditionImmunities','condition_immunities','conditionImmunity'),
    languages:terms('languages','language'),
  };
}

function formatStatValues(values: Record<string, string[]>): StatLine[] {
  return CREATURE_STAT_FIELDS.filter(field => values[field.key].length > 0)
    .map(field => ({label:field.label,text:values[field.key].join(' · ')}));
}

/** Read the captured bestiary data. Unknown or absent entries are not fabricated. */
export function creatureStatLines(block: Record<string, unknown>): StatLine[] {
  return formatStatValues(statValues(block));
}

/** Reuse the character's damage cards for unambiguous types; retain conditional
 * or unfamiliar rules in full as text rather than depicting unconditional resistance. */
export function creatureStatPresentation(block: Record<string, unknown>, damageTypes: typeof DAMAGE_TYPES): {
  lines: StatLine[]; affinities: DamageAffinity[];
} {
  const values = statValues(block);
  const known = new Map<string,DamageType>();
  for (const [type, data] of Object.entries(damageTypes) as [DamageType, (typeof DAMAGE_TYPES)[DamageType]][]) {
    for (const label of [type, data.label, data.label + 's']) known.set(normalize(label),type);
  }
  const fields: Record<string,DamageAffinityKind> = {
    damageResistances:'resistance', damageImmunities:'immunity', damageVulnerabilities:'vulnerability',
  };
  const affinities = new Map<string,DamageAffinity>();
  for (const [field,kind] of Object.entries(fields)) {
    values[field] = values[field].filter(entry => {
      // Manual fields can contain a plain comma-separated list (e.g. "Froid, Feu, Foudre").
      // Convert the entire entry only when every part matches a known damage type exactly.
      const parts = entry.split(/,\s*(?:(?:et|and)\s+)?|\s+(?:et|and)\s+/i);
      const types = parts.map(part => known.get(normalize(part)));
      if (types.some(type => type === undefined)) return true;
      for (const type of types) if (type !== undefined) affinities.set(kind + ':' + type,{type,kind});
      return false;
    });
  }
  return {lines:formatStatValues(values), affinities:[...affinities.values()]};
}

export const CREATURE_STAT_FIELDS = [
  {key:'saves', label:'Jets de sauvegarde', placeholder:'DEX +5 ; CON +6'},
  {key:'skills', label:'Maîtrises / compétences', placeholder:'Perception +5 ; Discrétion +5'},
  {key:'damageResistances', label:'Résistances aux dégâts', placeholder:'Froid ; Foudre'},
  {key:'damageImmunities', label:'Immunités aux dégâts', placeholder:'Poison'},
  {key:'damageVulnerabilities', label:'Vulnérabilités aux dégâts', placeholder:'Feu'},
  {key:'conditionImmunities', label:'Immunités aux états', placeholder:'Empoisonné'},
  {key:'languages', label:'Langues', placeholder:'Abyssal ; Télépathie 36 m'},
] as const;
const FIELD_ALIASES: Record<string,string[]> = {
  damageResistances:['damage_resistances','resistances'], damageImmunities:['damage_immunities','immunities'],
  damageVulnerabilities:['damage_vulnerabilities','vulnerabilities'], conditionImmunities:['condition_immunities','conditionImmunity'],
  languages:['language'],
};
export function creatureStatEditorValues(block: Record<string, unknown>): Record<string,string> {
  const lines = creatureStatLines(block);
  return Object.fromEntries(CREATURE_STAT_FIELDS.map(field => [field.key, lines.find(line => line.label === field.label)?.text ?? '']));
}
const split = (value: string): string[] => value.split(/[;\n·]/).map(item => item.trim()).filter(Boolean);
const SAVE_SLUGS: Record<string,string> = {FOR:'strength',DEX:'dexterity',CON:'constitution',INT:'intelligence',SAG:'wisdom',CHA:'charisma'};
function toBonusStrings(value: string, kind: 'skill'|'save'): string[] {
  return split(value).map(item => {
    const match = item.match(/^(.+?)\s*([+-]\d+)$/);
    if (!match) return item;
    const name = normalize(match[1]);
    const slug = kind === 'save' ? SAVE_SLUGS[ABILITIES[name] ?? '']
      : Object.keys(SKILLS).find(key => key === name || normalize(SKILLS[key]) === name);
    return slug ? (kind === 'save' ? 'saving-throw-' : 'skill-') + slug + ' ' + match[2] : item;
  });
}
/** Only explicitly edited metadata is rewritten; imported entries survive unrelated saves. */
export function applyCreatureStatEdits(block: Record<string,unknown>, before: Record<string,string>, edits: Record<string,string>): void {
  if (before['skills'] !== edits['skills'] || before['saves'] !== edits['saves']) {
    block['proficiencies'] = {skills:toBonusStrings(edits['skills'] ?? '', 'skill'), savingThrows:toBonusStrings(edits['saves'] ?? '', 'save')};
    for (const key of ['skills','savingThrows','saving_throws','saves']) if (Object.hasOwn(block,key)) block[key] = null;
  }
  for (const [key,aliases] of Object.entries(FIELD_ALIASES)) {
    if (before[key] === edits[key]) continue;
    block[key] = split(edits[key] ?? '');
    for (const alias of aliases) if (Object.hasOwn(block,alias)) block[alias] = null;
  }
}
