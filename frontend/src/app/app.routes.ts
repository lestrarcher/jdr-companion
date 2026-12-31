import { Routes } from '@angular/router';
import { authGuard } from '@core/guards/auth-guard';
import { preparationGuard } from '@core/guards/preparation-guard';

export const routes: Routes = [
  {
    path: 'login',
    loadComponent: () =>
      import('./features/login/login').then(component => component.Login),
  },
  {
    path: 'campaigns/:campaignId/sessions/:sessionId/display',
    loadComponent: () =>
      import('./features/player-display/player-display').then(
        component => component.PlayerDisplay,
      ),
    canActivate: [authGuard],
  },
  {
    path: 'campaigns/:campaignId/sessions/:sessionId/player/:accessToken/level-up',
    loadComponent: () =>
      import(
        './features/player-level-up/player-level-up'
      ).then(
        (component) =>
          component.PlayerLevelUp,
      ),
  },
  {
    path: 'campaigns/:campaignId/sessions/:sessionId/player/:accessToken/spellbook',
    loadComponent: () => import('./features/player-spellbook/player-spellbook').then(component => component.PlayerSpellbook),
  },
  {
    path: 'campaigns/:campaignId/sessions/:sessionId/player/:accessToken/prepare-spells',
    loadComponent: () => import('./features/player-spell-preparation/player-spell-preparation').then(component => component.PlayerSpellPreparationPage),
    canDeactivate: [preparationGuard],
  },
  {
    path: 'campaigns/:campaignId/sessions/:sessionId/player/:accessToken/documents/:documentId/edit',
    loadComponent: () => import('./features/player-document-editor/player-document-editor').then(m => m.PlayerDocumentEditor),
    canDeactivate: [preparationGuard],
  },
  {
    path: 'campaigns/:campaignId/sessions/:sessionId/player/:accessToken',
    loadComponent: () =>
      import('./features/player-portal/player-portal').then(
        component => component.PlayerPortal,
      ),
    canDeactivate: [preparationGuard],
  },
  {
    path: '',
    loadComponent: () =>
      import('./features/mj-layout/mj-layout').then(component => component.MjLayout),
    canActivate: [authGuard],
    children: [
      {
        path: 'dnd/spell-policies',
        loadComponent: () => import('./features/spell-policies/spell-policies').then(component => component.SpellPolicies),
        canDeactivate: [preparationGuard],
      },
      {
        path: 'custom-content',
        redirectTo: 'dnd/reference', pathMatch: 'full',
      },
      {
        path: 'dnd/items',
        redirectTo: 'dnd/reference/official',
        pathMatch: 'full',
      },
      {
        path: 'dnd/reference/icons',
        data: { referenceScope: 'official', section: 'icons' },
        canDeactivate: [preparationGuard],
        loadComponent: () => import('./features/dnd-reference/feature-manager/feature-manager').then(component => component.FeatureManager),
      },
      {
        path: 'dnd/reference',
        canDeactivate: [preparationGuard],
        loadComponent: () =>
          import('./features/dnd-reference/feature-manager/feature-manager')
            .then(component => component.FeatureManager),
      },
        {
          path: 'dnd/reference/official',
          canDeactivate: [preparationGuard],
          data: { referenceScope: 'official' },
          loadComponent: () => import('./features/dnd-reference/feature-manager/feature-manager').then(component => component.FeatureManager),
        },
      {
        path: 'campaigns',
        loadComponent: () =>
          import('./features/campaign-list/campaign-list').then(
            component => component.CampaignList,
          ),
      },
      {
        path: 'campaigns/:campaignId/characters',
        loadComponent: () =>
          import('./features/campaign-characters/campaign-characters').then(
            component => component.CampaignCharacters,
          ),
      },
      {
        path: 'campaigns/:campaignId/characters/:characterId/spell-substitutions',
        canDeactivate: [preparationGuard],
        loadComponent: () => import('./features/character-spellbook/spell-substitutions').then(component => component.SpellSubstitutions),
      },
      {
        path: 'campaigns/:campaignId/characters/:characterId/spell-revision',
        canDeactivate: [preparationGuard],
        loadComponent: () => import('./features/character-spellbook/spell-revision').then(component => component.SpellRevision),
      },
      {
        path: 'campaigns/:campaignId/characters/:characterId/spellbook',
        canDeactivate: [preparationGuard],
        loadComponent: () => import('./features/character-spellbook/character-spellbook').then(component => component.CharacterSpellbook),
      },
      {
        path: 'campaigns/:campaignId/characters/new',
        loadComponent: () =>
          import('./features/character-builder/character-builder').then(
            component => component.CharacterBuilder,
          ),
      },
      {
        path: 'campaigns/:campaignId/characters/:characterId/spell-initialization',
        loadComponent: () => import('./features/spell-initialization-page/spell-initialization-page').then(component => component.SpellInitializationPage),
      },
      {
        path: 'campaigns/:campaignId/characters/:characterId/level-up',
        loadComponent: () => import('./features/character-level-up-page/character-level-up-page').then(component => component.CharacterLevelUpPage),
      },
      {
        path: 'campaigns/:campaignId/characters/:characterId',
        loadComponent: () =>
          import('./features/character-detail/character-detail').then(
            component => component.CharacterDetail,
          ),
      },
      {
        path: 'campaigns/:campaignId/documents',
        canDeactivate: [preparationGuard],
        loadComponent: () => import('./features/campaign-documents/campaign-documents').then(component => component.CampaignDocuments),
      },
      {
        path: 'campaigns/:campaignId',
        loadComponent: () =>
          import('./features/campaign-detail/campaign-detail').then(
            component => component.CampaignDetail,
          ),
      },
      {
        path: 'campaigns/:campaignId/sessions/:sessionId/control',
        canDeactivate: [preparationGuard],
        loadComponent: () =>
          import('./features/control-dashboard/control-dashboard').then(
            component => component.ControlDashboard,
          ),
      },
      {
        path: '',
        pathMatch: 'full',
        redirectTo: 'campaigns',
      },
    ],
  },
  {
    path: '**',
    redirectTo: 'campaigns',
  },
];
