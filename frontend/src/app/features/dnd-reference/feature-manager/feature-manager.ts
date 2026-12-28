import { IconLibrary } from '../components/icon-library/icon-library';
import { TemporaryEffectManager } from '../components/temporary-effect-manager/temporary-effect-manager';
import { BeastFeatureManager } from '../components/beast-feature-manager/beast-feature-manager';
import { ItemReference } from '../item-reference/item-reference';
import { AuthService } from '@core/services/auth.service';
import { Component, inject, signal, viewChild } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { CustomContentApiService } from '@core/services/custom-content-api.service';
import { REFERENCE_EDITOR_SCOPE, REFERENCE_VIEW_ORIGIN, REFERENCE_READ_ONLY } from '@core/services/reference-editor-context';
import { ClassManager } from '../components/class-manager/class-manager';
import { FeatureDefinitionManager } from '../components/feature-definition-manager/feature-definition-manager';
import { FeatureRuleManager } from '../components/feature-rule-manager/feature-rule-manager';
import { RaceManager } from '../components/race-manager/race-manager';
import { ResourceDefinitionManager } from '../components/resource-definition-manager/resource-definition-manager';
import { SubclassManager } from '../components/subclass-manager/subclass-manager';
import { FeatManager } from '../components/feat-manager/feat-manager';
import { CommonActionIconManager } from '../components/common-action-icon-manager/common-action-icon-manager';
import { ProgressionManager } from '../components/progression-manager/progression-manager';
import { BackgroundEditor } from '../../custom-content/background-editor/background-editor';
import { SpellEditor } from '../../custom-content/spell-editor/spell-editor';
import { StartingEquipmentEditor } from '../components/starting-equipment-editor/starting-equipment-editor';
import { StartingTrinketEditor } from '../components/starting-trinket-editor/starting-trinket-editor';

type ManagerSection =
  | 'icons'
  | 'actions'
  | 'beasts'
  | 'items'
  | 'starting-equipment'
  | 'starting-trinkets'
  | 'classes'
  | 'races'
  | 'subclasses'
  | 'feats'
  | 'progressions'
  | 'features'
  | 'temporary-effects'
  | 'resources'
  | 'rules'
  | 'backgrounds'
  | 'spells';

interface ManagerTab {
  section: ManagerSection;
  label: string;
  description: string;
}

@Component({
  selector: 'app-feature-manager',
  standalone: true,
  providers: [CustomContentApiService,
    { provide: REFERENCE_VIEW_ORIGIN, useFactory: () => inject(ActivatedRoute).snapshot.data['referenceScope'] === 'official' ? 'OFFICIAL' : 'CUSTOM' },
    { provide: REFERENCE_EDITOR_SCOPE, useFactory: () => inject(REFERENCE_VIEW_ORIGIN) === 'OFFICIAL' && inject(AuthService).user()?.roles.includes('ROLE_REFERENCE_ADMIN') ? 'official' : 'custom' },
    { provide: REFERENCE_READ_ONLY, useFactory: () => inject(REFERENCE_VIEW_ORIGIN) === 'OFFICIAL' && inject(REFERENCE_EDITOR_SCOPE) !== 'official' }],
  imports: [
    IconLibrary,
    CommonActionIconManager,
    TemporaryEffectManager,
    ClassManager,
    BeastFeatureManager,
    ItemReference,
    RaceManager,
    SubclassManager,
    FeatureDefinitionManager,
    ResourceDefinitionManager,
    FeatureRuleManager,
    FeatManager,
    ProgressionManager,
    BackgroundEditor,
    SpellEditor,
    StartingEquipmentEditor,
    StartingTrinketEditor,
  ],
  templateUrl: './feature-manager.html',
  styleUrl: './feature-manager.scss',
})
export class FeatureManager {
  private readonly iconLibrary = viewChild(IconLibrary);
  private readonly commonActions = viewChild(CommonActionIconManager);
  private readonly startingEquipmentEditor = viewChild(StartingEquipmentEditor);
  private readonly startingTrinketEditor = viewChild(StartingTrinketEditor);
  private readonly route = inject(ActivatedRoute);
  canLeavePreparation(): boolean { return (this.iconLibrary()?.canDiscard() ?? true) && (this.commonActions()?.canDiscard() ?? true) && (this.startingEquipmentEditor()?.canDiscard() ?? true) && (this.startingTrinketEditor()?.canDiscard() ?? true); }
  private readonly backgroundEditor = viewChild(BackgroundEditor);
  private readonly spellEditor = viewChild(SpellEditor);
  protected readonly official = inject(REFERENCE_VIEW_ORIGIN) === 'OFFICIAL';
  protected readonly readOnly = inject(REFERENCE_READ_ONLY);
  protected readonly activeSection = signal<ManagerSection>(this.route.snapshot.data['section'] === 'icons' ? 'icons' : this.official ? 'races' : 'classes');

  protected readonly tabs: ManagerTab[] = [
    { section: 'items' as const, label: 'Équipement', description: this.official ? 'Objets et matériel officiels' : 'Mes objets personnalisés' },
    { section: 'starting-equipment', label: 'Équipement de départ', description: 'Configurations de classes et historiques' },
    { section: 'starting-trinkets', label: 'Babioles', description: 'Tables de résultats et tirages' },
    {
      section: 'classes',
      label: 'Classes',
      description: 'Dés de vie et progression magique',
    },
    {
      section: 'races',
      label: 'Races',
      description: 'Origines et bonus de caractéristiques',
    },
    {
      section: 'subclasses',
      label: 'Sous-classes',
      description: 'Spécialisations et progressions',
    },
    {
      section: 'feats',
      label: 'Dons',
      description: 'Talents et améliorations spéciales',
    },
    {
      section: 'backgrounds',
      label: 'Historiques',
      description: 'Origines et parcours des personnages',
    },
    {
      section: 'spells',
      label: 'Sorts',
      description: 'Grimoire et magie des personnages',
    },
    {
      section: 'progressions',
      label: 'Progressions',
      description: 'Jauges narratives et paliers',
    },
    {
      section: 'beasts',
      label: 'Bestiaire',
      description: 'Créatures, statistiques et capacités',
    },
    {
      section: 'features',
      label: 'Capacités',
      description: 'Actions, passifs et pouvoirs',
    },
    { section: 'actions', label: 'Actions communes', description: 'Icônes du tour de combat' },
    { section: 'icons', label: 'Bibliothèque d’icônes', description: 'Images partagées et utilisations' },
    { section: 'temporary-effects', label: 'Effets temporaires', description: 'Effets, bénéfices et durées' },
    {
      section: 'resources',
      label: 'Ressources',
      description: 'Jauges et règles de recharge',
    },
    {
      section: 'rules',
      label: 'Attributions',
      description: 'Déblocages selon les niveaux',
    },
  ];

  protected selectSection(section: ManagerSection): void {
    if (section === this.activeSection() || !(this.commonActions()?.canDiscard() ?? true) || !(this.iconLibrary()?.canDiscard() ?? true) || !(this.backgroundEditor()?.canDiscard() ?? true) || !(this.spellEditor()?.canDiscard() ?? true) || !(this.startingEquipmentEditor()?.canDiscard() ?? true) || !(this.startingTrinketEditor()?.canDiscard() ?? true)) return;
    this.activeSection.set(section);
  }
}
