export const GRANT_ACTIONS = [
  { id: 'dash', name: 'Foncer' },
  { id: 'disengage', name: 'Se désengager' },
  { id: 'hide', name: 'Se cacher' },
  { id: 'dodge', name: 'Esquiver' },
  { id: 'help', name: 'Aider' },
  { id: 'object', name: 'Utiliser un objet' },
  { id: 'attack', name: 'Attaquer' },
  { id: 'shove', name: 'Bousculer' },
  { id: 'sleight-of-hand', name: 'Escamotage' },
  { id: 'thieves-tools', name: 'Outils de voleur' },
  { id: 'search', name: 'Chercher' },
  { id: 'ready', name: 'Se tenir prêt' },
] as const;
export const GRANT_SECTIONS = [
  { id: 'action', name: 'Action' },
  { id: 'bonus', name: 'Action bonus' },
  { id: 'reaction', name: 'Réaction' },
  { id: 'free', name: 'Action libre' },
  { id: 'special', name: 'Déclenchement spécial' },
] as const;
export type CommonActionGrant = {
  action: typeof GRANT_ACTIONS[number]['id'];
  section: typeof GRANT_SECTIONS[number]['id'];
  cost: number;
  condition: string;
  effect: string;
};
export interface CommonActionGrantConfiguration {
  hideParent: boolean;
  grants: CommonActionGrant[];
}
